<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The Candidate FAQ (12 Dec 2026, Stage 2 of Eshcol_WhatsApp_Answers_Architecture_12Dec2026.md): how Eshcol works for
 * job seekers, as Benjamin agreed it, kept in kb_entries and edited at Settings › WhatsApp answers.
 *
 *  - match(): Recruit's own search, free: the few entries whose "asked as" words are in a message. Only those go to
 *    Claude with the candidate's facts, so a message costs about Rs 0.60 rather than the whole document each time.
 *  - isAcknowledgement(): "ok", "thank you", "done", an emoji, their phone's away message. Marked read without asking
 *    Claude at all (about half of all messages, cost nil).
 * An entry marked "for_you" tells Claude to leave that kind of question for Benjamin.
 */
final class CandidateFaq
{
    public const MATCH_MAX = 4;

    public function __construct(private readonly App $app)
    {
    }

    public function entries(string $section = 'candidate', bool $activeOnly = true): array
    {
        try {
            return $this->app->db->all('SELECT * FROM kb_entries WHERE section = ?' . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY sort, id', [$section]);
        } catch (\PDOException) {
            return []; // before update 110/111
        }
    }

    /** The entries that match a message, best first. */
    public function match(string $text, string $section = 'candidate', int $k = self::MATCH_MAX): array
    {
        return self::best($text, $this->entries($section), $k);
    }

    /** Pure: scores each entry by its "asked as" phrases found in the text. A phrase of several words counts more. */
    public static function best(string $text, array $entries, int $k = self::MATCH_MAX): array
    {
        $t = ' ' . self::norm($text) . ' ';
        if (trim($t) === '') {
            return [];
        }
        $scored = [];
        foreach ($entries as $e) {
            $score = 0;
            foreach (explode(',', (string) $e['asked_as']) as $p) {
                $p = self::norm($p);
                if ($p === '' || mb_strlen($p) < 2) {
                    continue;
                }
                if (str_contains($t, " $p ")) {
                    $score += 1 + substr_count($p, ' ') * 2;
                }
            }
            if ($score > 0) {
                $scored[] = [$score, (int) ($e['sort'] ?? 0), $e];
            }
        }
        usort($scored, fn ($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        return array_map(fn ($s) => $s[2], array_slice($scored, 0, $k));
    }

    /** Lower case, words only (apostrophes dropped: "can't" is "cant"). Pure. */
    public static function norm(string $s): string
    {
        $s = mb_strtolower(str_replace(["'", '’'], '', $s));
        $s = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /**
     * A message that needs no reply: thanks, ok, done, a greeting on its own, only emoji, or their phone's away message.
     * Pure. Kept narrow on purpose: anything else goes to Claude.
     */
    public static function isAcknowledgement(string $text): bool
    {
        $raw = trim($text);
        if ($raw === '') {
            return false;
        }
        $n = self::norm($raw);
        if ($n === '') {
            return true; // emoji or punctuation only
        }
        if (preg_match('/\b(auto ?reply|automatic reply|automated message|i am (busy|driving|in a meeting|out of (the )?office)|(will|shall) (call|get back to) (you )?(later|soon)|currently (unavailable|not available)|not available (right )?now|cant talk now)\b/u', $n)) {
            return mb_strlen($n) < 160 && !str_contains($raw, '?');
        }
        $ack = '(ok|okay|okey|k|kk|okk|ok ok|thanks|thank you|thank u|thankyou|thanku|thx|tq|ty|done|received|noted|sure|fine|great|good|nice|alright|all right|welcome|hi|hello|hai|hii|hey|good morning|good afternoon|good evening|good night|gm|gn|sir|madam|mam|maam|ji)';
        $words = '(\s+(sir|madam|mam|maam|ji|so much|very much|a lot|bro|anna|akka|its done|it is done|well|then))*';
        return (bool) preg_match('/^(' . $ack . $words . ')(\s+' . $ack . $words . ')*$/u', $n);
    }

    // ---- Editing (Settings › WhatsApp answers) ----------------------------------------------------------------

    public function save(?int $id, array $in, int $userId): int
    {
        $row = [
            'title' => mb_substr(trim((string) ($in['title'] ?? '')), 0, 160),
            'asked_as' => mb_substr(trim((string) ($in['asked_as'] ?? '')), 0, 1000),
            'answer' => trim(AutoAnswers::clean((string) ($in['answer'] ?? ''))),
            'action' => ($in['action'] ?? '') === 'for_you' ? 'for_you' : 'answer',
            'active' => empty($in['active']) ? 0 : 1,
            'updated_by' => $userId,
        ];
        if ($row['title'] === '' || $row['answer'] === '') {
            return 0;
        }
        $db = $this->app->db;
        if ($id) {
            $db->update('kb_entries', $row, $id);
        } else {
            $row['section'] = ($in['section'] ?? '') === 'services' ? 'services' : 'candidate';
            $row['sort'] = (int) $db->col('SELECT COALESCE(MAX(sort), 0) + 10 FROM kb_entries WHERE section = ?', [$row['section']]);
            $id = $db->insert('kb_entries', $row);
        }
        Audit::log('faq_saved', null, null, ['entry' => $id, 'by' => $userId]);
        return $id;
    }
}
