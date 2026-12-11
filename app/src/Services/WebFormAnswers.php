<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Stage 3 (9 Dec 2026): the website's job forms ask the details we need straight away, all required: current pay, the
 * lowest pay they would accept, the time they need to join, whether they can work at the job's location, and the area
 * they live in. The form's email carries them as labelled rows ("Lowest they would accept: ₹18,000 a month"); this reads
 * them and saves them as the person's own answers, so the details form skips them and Recruit can decide the same day.
 * Older pages sent "Expected CTC" in rupees a year: still read.
 */
final class WebFormAnswers
{
    public function __construct(private readonly App $app)
    {
    }

    /** The answers in the email's text, by our own labels. Missing ones are left out. */
    public static function parse(string $text): array
    {
        $text = str_replace(["\u{00A0}", "\r"], [' ', ''], $text);
        $out = [];
        $money = function (string $label) use ($text): ?float {
            if (!preg_match('/' . $label . '\s*:?\s*(?:₹|Rs\.?|INR)?\s*([\d,]+(?:\.\d+)?)\s*(a\s+(month|year))?/iu', $text, $m)) {
                return null;
            }
            $v = (float) str_replace(',', '', $m[1]);
            $perMonth = strtolower($m[3] ?? '') === 'month';
            if ($v <= 0) {
                return 0.0;
            }
            if (!$perMonth && $v <= 100) {
                return round($v, 2); // written in lakhs ("4.5")
            }
            return round(($perMonth ? $v * 12 : $v) / 100000, 2);
        };
        foreach (['ctc_current_lpa' => 'Current CTC', 'ctc_min_lpa' => 'Lowest they would accept', 'ctc_expected_lpa' => 'Expected CTC'] as $k => $label) {
            $v = $money(preg_quote($label, '/'));
            if ($v !== null) {
                $out[$k] = $v;
            }
        }
        if (preg_match('/Time required to join\s*:?\s*(\d{1,3})\s*days?/iu', $text, $m)) {
            $out['notice_days'] = (int) $m[1];
        }
        if (preg_match('/Can work at the job location\s*:?\s*(Yes|No)\b/iu', $text, $m)) {
            $out['can_work'] = ucfirst(strtolower($m[1]));
        }
        if (preg_match('/Lives in\s*:?[ \t]*\n?[ \t]*([^\n]{2,120})/iu', $text, $m) && trim($m[1]) !== '') {
            $out['area'] = trim($m[1]);
        }
        // The PIN (11 Dec 2026): settles which of two places with the same name they mean.
        if (preg_match('/PIN code\s*:?\s*([1-9]\d{2}\s?\d{3})\b/iu', $text, $m)) {
            $out['pin'] = str_replace(' ', '', $m[1]);
        }
        return $out;
    }

    /**
     * Saves what the form gave on the person's record, marked as coming from them, and the "can work there" answer for
     * the position. Returns the fields saved.
     */
    public function apply(int $candidateId, ?int $roleId, array $a): array
    {
        $db = $this->app->db;
        $c = $db->one('SELECT id, location, pin_code, field_sources FROM candidates WHERE id = ?', [$candidateId]);
        if (!$c || !$a) {
            return [];
        }
        $src = json_decode((string) ($c['field_sources'] ?? '{}'), true) ?: [];
        $upd = [];
        foreach (['ctc_current_lpa', 'ctc_min_lpa', 'ctc_expected_lpa', 'notice_days'] as $col) {
            if (array_key_exists($col, $a)) {
                $upd[$col] = $a[$col];
                $src[$col] = 'candidate';
            }
        }
        if (!empty($a['area'])) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $a['area'])), fn ($p) => $p !== ''));
            $skills = new Skills($db);
            if ($parts) {
                $upd['locality'] = mb_substr($skills->canonical($parts[0], 'locality'), 0, 120);
                $src['locality'] = 'candidate';
            }
            if (count($parts) > 1 && trim((string) $c['location']) === '') {
                $upd['location'] = mb_substr(end($parts), 0, 120);
                $src['location'] = 'candidate';
            }
        }
        if (!empty($a['pin']) && preg_match('/^[1-9]\d{5}$/', (string) $a['pin'])) {
            $upd['pin_code'] = (string) $a['pin'];
            $src['pin_code'] = 'candidate';
        }
        if ($upd) {
            $upd['field_sources'] = json_encode($src);
            $db->update('candidates', $upd, $candidateId);
        }
        if (!empty($a['can_work'])) {
            $place = $roleId ? trim((string) $db->col('SELECT location FROM roles WHERE id = ?', [$roleId])) : '';
            $db->run('INSERT INTO web_answers (candidate_id, role_id, place, can_work) VALUES (?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE can_work = VALUES(can_work), created_at = NOW()', [$candidateId, $roleId ?: 0, mb_substr($place, 0, 120), $a['can_work'] === 'Yes' ? 1 : 0]);
        }
        $saved = array_values(array_diff(array_keys($upd), ['field_sources']));
        if (!empty($a['can_work'])) {
            $saved[] = 'can_work';
        }
        if ($saved) {
            Audit::log('web_form_answers', 'candidate', $candidateId, ['fields' => $saved, 'role' => $roleId]);
        }
        return $saved;
    }

    /** What they said on the website about working at this place (any position there): true, false, or null if not asked. */
    public function canWorkAt(int $candidateId, string $place): ?bool
    {
        $place = trim($place);
        if ($place === '') {
            return null;
        }
        $v = $this->app->db->col('SELECT can_work FROM web_answers WHERE candidate_id = ? AND place = ? ORDER BY created_at DESC LIMIT 1', [$candidateId, $place]);
        return $v === null || $v === false ? null : (bool) (int) $v;
    }
}
