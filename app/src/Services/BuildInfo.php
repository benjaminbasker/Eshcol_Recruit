<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * Stage 6 (10 Dec 2026): the build stamp the zip builder writes (BUILD.json: when it was built, from which commit, the
 * tests it passed, every file in it), and the files on the server that are not in it: left over from older versions,
 * because unzipping over the old app adds and replaces files but never removes any.
 */
final class BuildInfo
{
    /** Folders that come only from the zip. Anything else in them is a leftover. */
    private const DIRS = ['public', 'src', 'views', 'templates', 'resources', 'migrations', 'bin'];

    public function __construct(private readonly string $root)
    {
    }

    public static function forApp(): self
    {
        return new self(dirname(__DIR__, 2));
    }

    public function info(): ?array
    {
        $j = json_decode((string) @file_get_contents($this->root . '/BUILD.json'), true);
        return is_array($j) ? $j : null;
    }

    /** Leftover files (relative paths), at most $max; null when there is no build stamp to compare with. */
    public function leftovers(int $max = 50): ?array
    {
        $info = $this->info();
        if (!$info || empty($info['files'])) {
            return null;
        }
        $known = array_flip($info['files']);
        $out = [];
        foreach (self::DIRS as $d) {
            $dir = $this->root . '/' . $d;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($this->root) + 1));
                // The server's own files: error logs and the like.
                if (preg_match('#(^|/)(error_log|\.well-known/|php_errorlog)|\.log$#i', $rel)) {
                    continue;
                }
                if (!isset($known[$rel])) {
                    $out[] = $rel;
                    if (count($out) >= $max) {
                        break 2;
                    }
                }
            }
        }
        sort($out);
        return $out;
    }
}
