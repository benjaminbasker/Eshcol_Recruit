<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Anthropic\Client;
use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The trial (12 Dec 2026, Stage 4 of Eshcol_WhatsApp_Answers_Architecture_12Dec2026.md). The last 30 days of messages,
 * from candidates (WhatsApp and email) and from numbers not in Recruit, read again by Claude exactly as the live answers
 * would read them today, but nothing is sent, marked read, emailed or logged as an answer. Benjamin marks each result
 * on Settings › WhatsApp answers › Trial. Go-live bar (decision 5): no wrong fact, and at least 9 in 10 of the answers
 * it would give marked right. A run is worked through by the scheduled job, a batch every few minutes.
 */
final class AnswerTrial
{
    public const DAYS = 30;
    public const MAX_ITEMS = 400;
    public const BATCH = 20;
    public const MARKS = [
        'right' => 'Right',
        'wrong_fact' => 'Wrong fact',
        'poor' => 'Facts right, wording poor',
        'leave' => 'Should have been left for me',
        'could_answer' => 'Could have answered',
    ];

    public function __construct(private readonly App $app, private readonly ?Client $client = null)
    {
    }

    public function latest(): ?array
    {
        try {
            return $this->app->db->one('SELECT * FROM answer_trial_runs ORDER BY id DESC LIMIT 1') ?: null;
        } catch (\PDOException) {
            return null; // before update 113
        }
    }

    /** Picks the messages and queues them. Returns the run id. */
    public function start(int $userId, int $days = self::DAYS): int
    {
        $db = $this->app->db;
        $run = $db->insert('answer_trial_runs', ['started_by' => $userId ?: null, 'days' => $days]);
        $n = 0;
        // Candidates: the last line of each burst (no further line from them within 10 minutes), not a button tap or removal.
        foreach ($db->all("SELECT m.id, m.candidate_id, m.source, m.body, m.received_at FROM candidate_messages m
            WHERE m.direction = 'in' AND m.removal = 'none' AND m.received_at > NOW() - INTERVAL " . (int) $days . " DAY
              AND m.body IS NOT NULL AND m.body <> '' AND m.body NOT LIKE 'Tapped on WhatsApp:%'
              AND NOT EXISTS (SELECT 1 FROM candidate_messages n WHERE n.candidate_id = m.candidate_id AND n.source = m.source AND n.direction = 'in'
                  AND (n.received_at > m.received_at OR (n.received_at = m.received_at AND n.id > m.id)) AND n.received_at <= m.received_at + INTERVAL " . AutoAnswers::WAIT_MINUTES . " MINUTE)
            ORDER BY m.id DESC LIMIT " . self::MAX_ITEMS) as $m) {
            if ($m['source'] === 'whatsapp' && WaAutoReply::match((string) $m['body'], 'text', true) !== null) {
                continue; // a whole-message keyword: the keyword reply answers it, not Claude
            }
            $n += $db->run('INSERT IGNORE INTO answer_trials (run_id, kind, source_id, candidate_id, channel, received_at, their_text) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$run, 'candidate', $m['id'], $m['candidate_id'], $m['source'] === 'whatsapp' ? 'whatsapp' : 'email', $m['received_at'], mb_substr((string) $m['body'], 0, 1500)])->rowCount();
        }
        // Numbers not in Recruit: the same, leaving out what a keyword reply settles (a short message with a keyword).
        foreach ($db->all("SELECT w.id, w.from_number, w.body, w.received_at FROM whatsapp_inbox w
            WHERE w.kind = 'text' AND w.candidate_id IS NULL AND w.from_number IS NOT NULL AND w.body IS NOT NULL AND w.body <> ''
              AND w.received_at > NOW() - INTERVAL " . (int) $days . " DAY
              AND NOT EXISTS (SELECT 1 FROM whatsapp_inbox n WHERE n.from_number = w.from_number AND n.kind = 'text' AND (n.received_at > w.received_at OR (n.received_at = w.received_at AND n.id > w.id))
                  AND n.received_at <= w.received_at + INTERVAL " . AutoAnswers::WAIT_MINUTES . " MINUTE)
              AND NOT EXISTS (SELECT 1 FROM candidates c WHERE c.phone_norm = w.from_number)
            ORDER BY w.id DESC LIMIT " . self::MAX_ITEMS) as $w) {
            if (WaAutoReply::words((string) $w['body']) < WaAutoReply::LONG_WORDS && WaAutoReply::match((string) $w['body']) !== null) {
                continue;
            }
            $n += $db->run('INSERT IGNORE INTO answer_trials (run_id, kind, source_id, from_number, channel, received_at, their_text) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$run, 'stranger', $w['id'], $w['from_number'], 'whatsapp', $w['received_at'], mb_substr((string) $w['body'], 0, 1500)])->rowCount();
        }
        $db->run('UPDATE answer_trial_runs SET total = ?, finished_at = ? WHERE id = ?', [$n, $n ? null : date('Y-m-d H:i:s'), $run]);
        Audit::log('answer_trial_started', null, null, ['run' => $run, 'messages' => $n]);
        return $run;
    }

    /** The scheduled job: the next batch of the current run. */
    public function process(int $max = self::BATCH): string
    {
        $run = $this->latest();
        if (!$run || $run['finished_at'] !== null || (!$this->client && !CvReader::available($this->app))) {
            return '';
        }
        $db = $this->app->db;
        $done = 0;
        foreach ($db->all("SELECT * FROM answer_trials WHERE run_id = ? AND status = 'waiting' ORDER BY id LIMIT " . (int) $max, [$run['id']]) as $t) {
            try {
                $this->one($t);
                $done++;
            } catch (\RuntimeException $e) {
                if (str_starts_with($e->getMessage(), 'busy') || str_starts_with($e->getMessage(), 'stop')) {
                    break;
                }
                $db->run("UPDATE answer_trials SET status = 'failed', why = ?, done_at = NOW() WHERE id = ?", [mb_substr($e->getMessage(), 0, 300), $t['id']]);
            }
        }
        if (!$db->col("SELECT 1 FROM answer_trials WHERE run_id = ? AND status = 'waiting' LIMIT 1", [$run['id']])) {
            $db->run('UPDATE answer_trial_runs SET finished_at = NOW() WHERE id = ?', [$run['id']]);
        }
        return $done ? "Trial: $done messages read" : '';
    }

    /** One past message through the live pipeline in trial mode. @throws \RuntimeException */
    private function one(array $t): void
    {
        $db = $this->app->db;
        if ($t['kind'] === 'candidate') {
            $m = $db->one('SELECT * FROM candidate_messages WHERE id = ?', [$t['source_id']]);
            if (!$m) {
                $db->run("UPDATE answer_trials SET status = 'failed', why = 'The message is no longer in Recruit.', done_at = NOW() WHERE id = ?", [$t['id']]);
                return;
            }
            $a = new AutoAnswers($this->app, $this->client);
            $a->trial = true;
            $a->handle($m);
            $r = $a->trialResult ?? [];
            $text = $a->trialQuestion ?? (string) $m['body'];
        } else {
            $w = $db->one('SELECT * FROM whatsapp_inbox WHERE id = ?', [$t['source_id']]);
            if (!$w) {
                $db->run("UPDATE answer_trials SET status = 'failed', why = 'The message is no longer in Recruit.', done_at = NOW() WHERE id = ?", [$t['id']]);
                return;
            }
            $s = new StrangerAnswers($this->app, $this->client);
            $s->trial = true;
            $s->handle($w);
            $r = $s->trialResult ?? [];
            $text = (string) ($r['text'] ?? '') ?: (string) $w['body'];
        }
        $db->run("UPDATE answer_trials SET status = 'done', their_text = ?, sender = ?, outcome = ?, reply = ?, why = ?, facts_used = ?, missing_fact = ?, stopped_by = ?, cost_usd = ?, done_at = NOW() WHERE id = ?", [
            mb_substr($text, 0, 1500), $r['sender'] ?? null, $r['outcome'] ?? 'for_you', $r['reply'] ?? null, isset($r['why']) ? mb_substr((string) $r['why'], 0, 300) : null,
            !empty($r['facts_used']) ? mb_substr((string) $r['facts_used'], 0, 600) : null, !empty($r['missing']) ? mb_substr((string) $r['missing'], 0, 300) : null,
            $r['stopped'] ?? null, $r['cost'] ?? null, $t['id']]);
    }

    /** His mark on one result; the same mark again takes it off. */
    public function mark(int $id, string $mark, ?string $note = null): bool
    {
        $db = $this->app->db;
        $row = $db->one('SELECT id, mark FROM answer_trials WHERE id = ?', [$id]);
        if (!$row || !isset(self::MARKS[$mark])) {
            return false;
        }
        $new = $row['mark'] === $mark && ($note === null || trim($note) === '') ? null : $mark;
        $db->run('UPDATE answer_trials SET mark = ?, note = COALESCE(?, note), marked_at = ? WHERE id = ?',
            [$new, $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null, $new ? date('Y-m-d H:i:s') : null, $id]);
        return true;
    }

    /** Counts for a run and whether the go-live bar is met. */
    public function summary(int $runId): array
    {
        $db = $this->app->db;
        $c = fn (string $where) => (int) $db->col("SELECT COUNT(*) FROM answer_trials WHERE run_id = ? AND $where", [$runId]);
        $s = [
            'total' => $c('1'), 'waiting' => $c("status = 'waiting'"), 'failed' => $c("status = 'failed'"),
            'answered' => $c("outcome = 'answered'"), 'no_reply' => $c("outcome = 'no_reply'"), 'for_you' => $c("outcome = 'for_you'"),
            'answered_marked' => $c("outcome = 'answered' AND mark IS NOT NULL"), 'right' => $c("outcome = 'answered' AND mark = 'right'"),
            'wrong_fact' => $c("mark = 'wrong_fact'"), 'poor' => $c("outcome = 'answered' AND mark = 'poor'"), 'leave' => $c("outcome = 'answered' AND mark = 'leave'"),
            'could_answer' => $c("mark = 'could_answer'"), 'marked' => $c('mark IS NOT NULL'),
            'cost' => (float) $db->col('SELECT COALESCE(SUM(cost_usd), 0) FROM answer_trials WHERE run_id = ?', [$runId]),
        ];
        $s['right_share'] = $s['answered_marked'] ? (float) $s['right'] / $s['answered_marked'] : 0.0;
        $s['all_answers_marked'] = $s['answered'] > 0 && $s['answered_marked'] === $s['answered'];
        $s['bar_met'] = $s['waiting'] === 0 && $s['all_answers_marked'] && $s['wrong_fact'] === 0 && $s['right_share'] >= 0.9;
        return $s;
    }

    /** The results of a run for the marking page. $show: answered | left | all. */
    public function items(int $runId, string $show = 'answered'): array
    {
        $where = match ($show) {
            'left' => "outcome IN ('for_you', 'no_reply')",
            'unmarked' => "outcome = 'answered' AND mark IS NULL",
            'all' => '1',
            default => "outcome = 'answered'",
        };
        return $this->app->db->all("SELECT t.*, c.full_name FROM answer_trials t LEFT JOIN candidates c ON c.id = t.candidate_id
            WHERE t.run_id = ? AND t.status <> 'waiting' AND $where ORDER BY t.received_at DESC, t.id DESC LIMIT 500", [$runId]);
    }
}
