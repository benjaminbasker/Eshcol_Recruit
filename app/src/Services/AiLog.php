<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * One log of every Claude call (4 Dec 2026, step 0 of the AI review): what it was for, the model, tokens, time
 * taken, batch or not, and whether it worked. Never stops the work it records: a problem writing the log is ignored.
 */
final class AiLog
{
    /** The tasks, in the words the Reports page shows. */
    public const TASKS = [
        'reading' => 'Reading CVs', 'categories' => 'Field of work', 'kind_of_work' => 'Same kind of work',
        'assessment' => 'Assessments', 'jd_checklist' => 'Requirements from the JD', 'fair_check' => 'Fair check',
        'cv_analysis' => 'CV analysis', 'rule_suggestions' => 'Rule suggestions', 'new_terms' => 'New terms',
        'ask_first' => 'Sorting old CVs', 'requirement_words' => 'Other words for requirements', 'requirement_learn' => 'Words learnt from CVs',
    ];

    /** A call that answered (with $problem: answered but declined, still charged). $t0: microtime(true) just before the call (null in a batch, which has no time of its own). */
    public static function record(App $app, string $task, string $model, object $usage, float $cost, ?float $t0 = null, bool $batch = false, ?string $problem = null): void
    {
        self::write($app, [
            'task' => $task, 'model' => mb_substr($model, 0, 60),
            'tokens_in' => (int) ($usage->inputTokens ?? 0), 'tokens_out' => (int) ($usage->outputTokens ?? 0),
            'cache_read' => (int) ($usage->cacheReadInputTokens ?? 0), 'cache_write' => (int) ($usage->cacheCreationInputTokens ?? 0),
            'cost_usd' => $cost, 'ms' => $t0 !== null ? (int) round((microtime(true) - $t0) * 1000) : null,
            'batch' => $batch ? 1 : 0, 'ok' => $problem === null ? 1 : 0, 'error' => $problem !== null ? mb_substr($problem, 0, 200) : null,
        ]);
    }

    /** A call that failed (refused key, busy, an error from Claude). */
    public static function failed(App $app, string $task, string $model, \Throwable|string $error, ?float $t0 = null, bool $batch = false): void
    {
        $msg = is_string($error) ? $error : (get_class($error) === \RuntimeException::class ? $error->getMessage() : (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());
        self::write($app, [
            'task' => $task, 'model' => mb_substr($model, 0, 60), 'ms' => $t0 !== null ? (int) round((microtime(true) - $t0) * 1000) : null,
            'batch' => $batch ? 1 : 0, 'ok' => 0, 'error' => mb_substr(preg_replace('/\s+/', ' ', $msg), 0, 200),
        ]);
    }

    /** Runs one call to Claude; if it throws, the failure is logged (with the time taken) and thrown on. */
    public static function call(App $app, string $task, string $model, callable $fn, bool $batch = false): mixed
    {
        $t0 = microtime(true);
        try {
            return $fn();
        } catch (\Throwable $e) {
            self::failed($app, $task, $model, $e, $t0, $batch);
            throw $e;
        }
    }

    private static function write(App $app, array $row): void
    {
        try {
            $app->db->insert('ai_calls', $row);
        } catch (\Throwable $e) {
            // The log is never a reason for the work to fail.
            App::logError('AI call log', $e);
        }
    }

    /**
     * This period, per task: calls, failed, batch, tokens in and out, average and slowest seconds, cost (US$).
     * @return array<string, array{task: string, label: string, calls: int, failed: int, batch: int, tin: int, tout: int, avg_s: ?float, max_s: ?float, cost: float}>
     */
    public static function byTask(App $app, string $from, string $to): array
    {
        $out = [];
        try {
            $rows = $app->db->all("SELECT task, COUNT(*) AS calls, SUM(ok = 0) AS failed, SUM(batch) AS batch, SUM(tokens_in) AS tin, SUM(tokens_out) AS tout,
                    AVG(ms) AS avg_ms, MAX(ms) AS max_ms, SUM(cost_usd) AS cost FROM ai_calls WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY task ORDER BY cost DESC", [$from, $to]);
        } catch (\Throwable $e) {
            App::logError('AI calls report', $e);
            return [];
        }
        foreach ($rows as $r) {
            $out[$r['task']] = ['task' => $r['task'], 'label' => self::TASKS[$r['task']] ?? $r['task'], 'calls' => (int) $r['calls'], 'failed' => (int) $r['failed'],
                'batch' => (int) $r['batch'], 'tin' => (int) $r['tin'], 'tout' => (int) $r['tout'],
                'avg_s' => $r['avg_ms'] !== null ? round((float) $r['avg_ms'] / 1000, 1) : null, 'max_s' => $r['max_ms'] !== null ? round((float) $r['max_ms'] / 1000, 1) : null,
                'cost' => (float) $r['cost']];
        }
        return $out;
    }
}
