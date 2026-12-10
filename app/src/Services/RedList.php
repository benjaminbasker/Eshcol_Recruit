<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The red list (Benjamin, 18 Nov 2026): a hard rejection is a verdict on the person, not the role -
 * their profile won't help us at all, the details they gave are insufficient, or they showed an
 * attitude problem. Once red-listed, they are left out of everything where we reach out (database
 * search, adding to roles, shortlists, screening, interview invitations), same as "Unreliable".
 */
final class RedList
{
    public function __construct(private readonly App $app)
    {
    }

    public function mark(int $candidateId, string $reason, ?int $userId): void
    {
        $this->app->db->run('UPDATE candidates SET red_listed_at = NOW(), red_listed_reason = ?, red_listed_by = ? WHERE id = ? AND red_listed_at IS NULL',
            [mb_substr(trim($reason), 0, 300) ?: null, $userId, $candidateId]);
        Audit::log('candidate_red_listed', 'candidate', $candidateId, ['reason' => $reason]);
    }

    public function clear(int $candidateId, ?int $userId): void
    {
        $this->app->db->run('UPDATE candidates SET red_listed_at = NULL, red_listed_reason = NULL, red_listed_by = NULL, red_list_permanent = 0 WHERE id = ?', [$candidateId]);
        Audit::log('candidate_red_listed_cleared', 'candidate', $candidateId);
    }

    /** Months before a mark is reviewed (plan 2.3, 10 Dec 2026). */
    public const REVIEW_MONTHS = 12;

    /** The day the mark lifts by itself, or null when it is permanent (or there is no mark). */
    public static function reviewOn(array $c): ?string
    {
        if (empty($c['red_listed_at']) || !empty($c['red_list_permanent'])) {
            return null;
        }
        return date('Y-m-d', strtotime((string) $c['red_listed_at'] . ' +' . self::REVIEW_MONTHS . ' months'));
    }

    /** The "Permanent" tick: kept off for good, never reviewed. */
    public function setPermanent(int $candidateId, bool $permanent): void
    {
        $this->app->db->run('UPDATE candidates SET red_list_permanent = ? WHERE id = ? AND red_listed_at IS NOT NULL', [$permanent ? 1 : 0, $candidateId]);
        Audit::log($permanent ? 'candidate_red_list_permanent' : 'candidate_red_list_review', 'candidate', $candidateId);
    }

    /**
     * Nightly: marks older than REVIEW_MONTHS, not permanent, are lifted. The person can be put forward again, and
     * "Red-listed before: reason · date" stays on their record as a badge. Logged, no message to anyone.
     */
    public function reviewDue(): int
    {
        $db = $this->app->db;
        $due = $db->all('SELECT id, red_listed_at, red_listed_reason FROM candidates
            WHERE red_listed_at IS NOT NULL AND red_list_permanent = 0 AND red_listed_at < NOW() - INTERVAL ' . self::REVIEW_MONTHS . ' MONTH');
        foreach ($due as $c) {
            $db->run('UPDATE candidates SET red_listed_before = ?, red_listed_at = NULL, red_listed_reason = NULL, red_listed_by = NULL WHERE id = ? AND red_list_permanent = 0',
                [mb_substr(self::describe($c), 0, 400), (int) $c['id']]);
            Audit::log('candidate_red_list_reviewed', 'candidate', (int) $c['id'], ['after_months' => self::REVIEW_MONTHS]);
        }
        return count($due);
    }

    /** "Red-listed: too high salary expectation · 18 Nov 2026" */
    public static function describe(array $c): string
    {
        if (empty($c['red_listed_at'])) {
            return '';
        }
        return 'Red-listed' . (!empty($c['red_listed_reason']) ? ': ' . $c['red_listed_reason'] : '') . ' · ' . date('j M Y', strtotime((string) $c['red_listed_at']));
    }
}
