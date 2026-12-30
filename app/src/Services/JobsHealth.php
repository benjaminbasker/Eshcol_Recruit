<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Scheduled jobs health (B8, 14 Nov 2026): the five-minute job's tasks, when each last ran, how long it
 * took, and whether it failed; plus the queues that build up when something is stuck. Shown in
 * Settings › System; a task that failed twice in a row also shows on My day.
 */
final class JobsHealth
{
    public const NAMES = [
        'mail' => 'Sending emails', 'mail_intake' => 'Reading the resume@ inbox', 'ai_read' => 'Claude reading CVs', 'categorise' => 'Categorising CVs',
        'fit' => "Claude's assessments (batches)", 'questionnaires' => 'Details-request reminders', 'cv_requests' => '"Share your updated CV" emails', 'ask_first' => 'Sorting old CVs', 'interviews' => 'Interview reminders', 'backup' => 'Nightly backup',
        'cv_sync' => 'Off-site copy of CVs', 'retention' => 'Keeping-period check', 'digest' => 'Monday summary', 'cleanup' => 'Clean-up', 'audit_trim' => 'Activity log trim',
    ];

    public function __construct(private readonly App $app)
    {
    }

    /** What a run that stopped without finishing is recorded as. */
    public const STOPPED = 'Stopped without finishing (out of memory or time). It now runs after the other jobs.';

    // Audit H1 (24 Dec 2026): running out of memory or time stops the whole five-minute job at once, and nothing can
    // catch it. So each task is noted before it starts; a note still there at the next run is the task that stopped it.

    public function starting(string $task): void
    {
        $this->app->db->run("INSERT INTO settings (k, v) VALUES ('cron_running', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$task . '|' . date('Y-m-d H:i:s')]);
    }

    public function finished(): void
    {
        $this->app->db->run("UPDATE settings SET v = '' WHERE k = 'cron_running'");
    }

    /** The task that stopped the last run, if one did: recorded as a failure, once. */
    public function recordStopped(bool $canRecord = true): ?string
    {
        [$task, $at] = array_pad(explode('|', (string) $this->app->setting('cron_running', ''), 2), 2, '');
        if ($task === '') {
            return null;
        }
        if ($canRecord) {
            $this->app->db->run('INSERT INTO job_runs (task, started_at, seconds, ok, message) VALUES (?, ?, 0, 0, ?)', [$task, $at ?: date('Y-m-d H:i:s'), self::STOPPED]);
        }
        $this->finished();
        return $task;
    }

    /** Emails first, and the task that stopped the last run at the very end, so it can't hold up the others again. */
    public static function order(array $tasks, ?string $stopped): array
    {
        if (isset($tasks['mail'])) {
            $tasks = ['mail' => $tasks['mail']] + $tasks;
        }
        if ($stopped !== null && isset($tasks[$stopped])) {
            $t = $tasks[$stopped];
            unset($tasks[$stopped]);
            $tasks[$stopped] = $t;
        }
        return $tasks;
    }

    /** Each task: its last run, its last failure, and failures in a row. */
    public function tasks(): array
    {
        $db = $this->app->db;
        $out = [];
        foreach ($db->all('SELECT task, MAX(id) AS last FROM job_runs GROUP BY task') as $r) {
            $last = $db->one('SELECT * FROM job_runs WHERE id = ?', [$r['last']]);
            $recent = $db->all('SELECT ok FROM job_runs WHERE task = ? ORDER BY id DESC LIMIT 5', [$r['task']]);
            $streak = 0;
            foreach ($recent as $x) {
                if ((int) $x['ok'] === 1) {
                    break;
                }
                $streak++;
            }
            $out[$r['task']] = ['name' => self::NAMES[$r['task']] ?? $r['task'], 'last' => $last, 'failing' => $streak,
                'last_fail' => $db->one('SELECT started_at, message FROM job_runs WHERE task = ? AND ok = 0 ORDER BY id DESC LIMIT 1', [$r['task']]),
                'runs_24h' => (int) $db->col('SELECT COUNT(*) FROM job_runs WHERE task = ? AND started_at > NOW() - INTERVAL 1 DAY', [$r['task']]),
                'slowest_24h' => (float) $db->col('SELECT MAX(seconds) FROM job_runs WHERE task = ? AND started_at > NOW() - INTERVAL 1 DAY', [$r['task']])];
        }
        uksort($out, fn ($a, $b) => array_search($a, array_keys(self::NAMES), true) <=> array_search($b, array_keys(self::NAMES), true));
        return $out;
    }

    /** What is waiting in each queue right now. */
    public function queues(): array
    {
        $db = $this->app->db;
        $n = fn (string $sql) => (int) $db->col($sql);
        return [
            'Emails waiting to send' => $n("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'"),
            'Emails failed (last 7 days)' => $n("SELECT COUNT(*) FROM email_queue WHERE status = 'failed' AND created_at > NOW() - INTERVAL 7 DAY"),
            'CVs waiting for Claude to read' => $n("SELECT COUNT(*) FROM cv_ai_reads WHERE status IN ('pending','reading')"),
            'CVs waiting to be categorised' => $n("SELECT COUNT(*) FROM categorise_queue WHERE status IN ('pending','working')"),
            'Assessments waiting' => $n("SELECT COUNT(*) FROM fit_assessments WHERE status = 'pending'"),
            'Assessments with Claude (batch)' => $n("SELECT COUNT(*) FROM fit_assessments WHERE status = 'batched'"),
        ];
    }

    /**
     * Emails and WhatsApp files put aside in the last 7 days because they stopped the reader twice (audit H1, 24 Dec 2026):
     * a person may be waiting behind them, so My day names them. @return list<array{0: string, 1: string}> who it is from, and the page
     */
    public function putAside(): array
    {
        $db = $this->app->db;
        $out = [];
        foreach ($db->all('SELECT from_name, from_email, subject FROM mail_intake WHERE outcome = ? AND detail = ? AND created_at > NOW() - INTERVAL 7 DAY ORDER BY id DESC LIMIT 5', ['failed', MailIntake::PUT_ASIDE]) as $m) {
            $out[] = ['the email "' . mb_strimwidth((string) $m['subject'], 0, 60, '…') . '" from ' . (trim((string) $m['from_name']) ?: $m['from_email']), '/settings/inbox'];
        }
        foreach ($db->all("SELECT from_number FROM whatsapp_inbox WHERE handled = 'cv_failed_stopped' AND received_at > NOW() - INTERVAL 7 DAY ORDER BY id DESC LIMIT 5") as $w) {
            $out[] = ['a WhatsApp file from +' . $w['from_number'], '/whatsapp'];
        }
        return $out;
    }

    /** Tasks that failed at least twice in a row, for My day. */
    public function failing(): array
    {
        return array_filter($this->tasks(), fn ($t) => $t['failing'] >= 2);
    }
}
