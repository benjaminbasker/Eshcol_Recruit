<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

/**
 * /health for an outside uptime monitor (plan 5.6, 11 Dec 2026). Public, and says nothing about anyone: "OK" with
 * status 200 when the site answers, the database answers and the scheduled jobs ran in the last 20 minutes; otherwise
 * status 503 and one short line saying which. The monitor emails Benjamin when it gets anything but 200.
 */
final class UptimeController extends Controller
{
    public const LATE_MINUTES = 20;

    public function health(): never
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('X-Robots-Tag: noindex');
        try {
            $beat = $this->app->setting(static::BEAT);
        } catch (\Throwable $e) {
            \Eshcol\Ats\App::logError('health check: database', $e);
            http_response_code(503);
            exit("DOWN: the database is not answering\n");
        }
        [$code, $line] = self::verdict($beat, time());
        http_response_code($code);
        exit($line . "\n");
    }

    /** The heartbeat setting this app's scheduled job writes on every run. */
    public const BEAT = 'cron_heartbeat';

    /** Pure: [status, line] for a heartbeat time (or none). */
    public static function verdict(?string $beat, int $now): array
    {
        if ($beat === null || $beat === '' || ($t = strtotime($beat)) === false) {
            return [503, 'LATE: the scheduled jobs have never run'];
        }
        $min = (int) floor(($now - $t) / 60);
        return $min <= self::LATE_MINUTES ? [200, 'OK'] : [503, "LATE: the scheduled jobs last ran $min minutes ago"];
    }
}
