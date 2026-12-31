<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * The screening numbers in one place (test report A7, 9 Dec 2026), so the checklist, automatic review, routing,
 * Recruit's shortlist and the score can never disagree. Pure: no database.
 */
final class ScreeningRules
{
    /** Salary over the budget that is still "to check", not a miss (Benjamin, 4 Dec 2026). */
    public const BUDGET_LEEWAY = 0.35; // 20% from 4 Dec 2026; 35% from 31 Dec 2026 (Benjamin: "make it 35%")

    /** Notice over the position's limit that is still "to check" (days). */
    public const NOTICE_LEEWAY_DAYS = 30;

    /** Grace at the top of an experience band (years). */
    public const BAND_TOP_GRACE = 0.5;

    /**
     * A salary in lakhs a year more than this many times the budget (or their current pay) looks like a monthly figure
     * typed as lakhs ("18" for ₹18,000 a month): always to check, never a reason to turn someone down (D1, 9 Dec 2026).
     */
    public const MONTHLY_SUSPECT_FACTOR = 3.0;

    /** Positions with a budget under this (lakhs a year) ask pay in rupees a month (D2, 9 Dec 2026). */
    public const MONTHLY_PAY_BELOW_LPA = 3.0;

    /** Inside the band, with the grace at the top. Null ends are open. */
    public static function inBand(?float $min, ?float $max, float $years): bool
    {
        return ($min === null || $years >= $min) && ($max === null || $years <= $max + self::BAND_TOP_GRACE);
    }

    /** Within the budget plus the leeway. */
    public static function withinLeeway(float $pay, float $budget): bool
    {
        return $pay <= $budget * (1 + self::BUDGET_LEEWAY) + 0.001;
    }

    /** Notice "to check" rather than a miss. */
    public static function noticeState(int $days, int $maxDays): string
    {
        return $days <= $maxDays ? 'ok' : ($days <= $maxDays + self::NOTICE_LEEWAY_DAYS ? 'check' : 'miss');
    }

    /**
     * Does this salary (lakhs a year) look like a monthly figure typed as lakhs? True when it is more than 3 times the
     * budget, or more than 3 times their current pay (when that is known and above zero).
     */
    public static function looksMonthly(?float $pay, ?float $budget, ?float $current = null): bool
    {
        if ($pay === null || $pay <= 0) {
            return false;
        }
        if ($budget !== null && $budget > 0 && $pay > $budget * self::MONTHLY_SUSPECT_FACTOR) {
            return true;
        }
        return $current !== null && $current > 0 && $pay > $current * self::MONTHLY_SUSPECT_FACTOR;
    }

    /** Does a position with this budget ask pay per month? */
    public static function asksMonthly(?float $budgetLpa): bool
    {
        return $budgetLpa !== null && $budgetLpa > 0 && $budgetLpa < self::MONTHLY_PAY_BELOW_LPA;
    }

    /** Rupees a month to lakhs a year (rounded to 2 places). */
    public static function monthlyToLpa(float $rupees): float
    {
        return round($rupees * 12 / 100000, 2);
    }

    /** Lakhs a year to rupees a month (rounded to the nearest 100). */
    public static function lpaToMonthly(float $lpa): int
    {
        return (int) (round($lpa * 100000 / 12 / 100) * 100);
    }

    /** "₹18,000" in the Indian grouping. */
    public static function rupees(float $v): string
    {
        $n = (string) (int) round($v);
        if (strlen($n) > 3) {
            $last = substr($n, -3);
            $rest = substr($n, 0, -3);
            $n = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last;
        }
        return '₹' . $n;
    }

    /**
     * Reads a monthly pay answer: "18000", "18,000", "₹ 18000", "18k", "18 thousand". Returns rupees, or null.
     * Pure: tested directly.
     */
    public static function parseMonthly(string $v): ?float
    {
        $v = mb_strtolower(trim($v));
        $v = str_replace(['₹', 'rs.', 'rs', 'inr', ',', ' ', '/-', 'permonth', 'pm', 'amonth', 'month'], '', $v);
        $mult = 1;
        if (preg_match('/^(\d+(?:\.\d+)?)(k|thousand)$/', $v, $m)) {
            $v = $m[1];
            $mult = 1000;
        }
        return is_numeric($v) && (float) $v >= 0 ? (float) $v * $mult : null;
    }
}
