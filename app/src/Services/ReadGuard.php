<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Keeps one bad file from stopping Recruit again and again (audit H1, 24 Dec 2026). A badly made PDF can use up all the
 * memory or time while it is read, and PHP then stops at once: nothing can catch it. So a mark is left before each
 * read and taken away after it. A mark still there with nobody reading means the last read of that file never
 * finished, and the file is not opened again (Claude or a person reads it instead).
 *
 * The mark is held with a file lock while the read runs. The system lets go of the lock when the program stops, however
 * it stops, so a file being read right now by another page is never mistaken for one that failed.
 */
final class ReadGuard
{
    /** Marks are forgotten after this long, so a later, better reader gets another try. */
    public const KEEP_DAYS = 30;
    /** An email or WhatsApp that stopped the whole job this many times is put aside. */
    public const MAX_STOPS = 2;

    /** @return array{0: bool, 1: mixed} [false, null] when the last read of this same file never finished */
    public static function read(string $path, callable $read): array
    {
        $mark = self::mark($path);
        $h = $mark !== null ? @fopen($mark, 'c+') : false;
        if (!$h) {
            return [true, $read()]; // nowhere to leave a mark: read as before
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);
            return [true, $read()]; // the same file is being read elsewhere right now
        }
        if (stream_get_contents($h) !== '') {
            flock($h, LOCK_UN);
            fclose($h);
            return [false, null];
        }
        fwrite($h, date('c'));
        fflush($h);
        try {
            return [true, $read()];
        } finally {
            ftruncate($h, 0);
            flock($h, LOCK_UN);
            fclose($h);
            @unlink($mark);
        }
    }

    /** Did the last read of this file never finish? */
    public static function stopped(string $path): bool
    {
        $mark = self::mark($path);
        return $mark !== null && is_file($mark) && (int) @filesize($mark) > 0;
    }

    /** Where the mark for this file goes: by its contents, so the same file under another name is known too. */
    private static function mark(string $path): ?string
    {
        try {
            $dir = App::get()->storage('reading');
        } catch (\LogicException) {
            $dir = sys_get_temp_dir() . '/eshcol-reading';
        }
        $sha = is_file($path) ? @hash_file('sha256', $path) : false;
        if (!$sha || (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir))) {
            return null;
        }
        return "$dir/$sha";
    }

    /** Old marks go (the hourly clean-up). */
    public static function prune(App $app): int
    {
        $n = 0;
        foreach (glob($app->storage('reading/*')) ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - self::KEEP_DAYS * 86400 && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }

    // ---- One email or WhatsApp at a time ----

    /** How many times the whole job stopped while it was on this item (slot: one per inbox). */
    public static function stops(App $app, string $slot, string $item): int
    {
        [$was, $n] = array_pad(explode('|', (string) $app->setting("reading_$slot", '')), 2, '0');
        return $was === $item ? (int) $n : 0;
    }

    /** Does the work on one item, noting it first. An ordinary error clears the note; only a sudden stop leaves it. */
    public static function item(App $app, string $slot, string $item, callable $do): mixed
    {
        $set = fn (string $v) => $app->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ["reading_$slot", $v]);
        $set($item . '|' . (self::stops($app, $slot, $item) + 1));
        try {
            return $do();
        } finally {
            $set('');
        }
    }
}
