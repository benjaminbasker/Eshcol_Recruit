<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Applies database updates from /migrations in filename order, once each.
 * Used by first-run setup, by Settings ("Apply updates"), and by bin/migrate.php,
 * so the live site never needs command-line access to be updated.
 */
final class Migrator
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * How long "no update waiting" is remembered between pages (plan 5.4, 10 Dec 2026). A new zip changes the
     * list of update files, which makes the remembered answer stale at once; the time limit only covers a
     * database put back from an older copy by hand.
     */
    public const REMEMBER_SECONDS = 300;

    /** This request's answer, so one page asks the database once, not once per panel. */
    private static ?array $memo = null;
    private static string $memoKey = '';

    /** @return string[] versions not yet applied */
    public function pending(): array
    {
        $files = $this->available();
        $key = $this->fingerprint($files);
        if (self::$memo !== null && self::$memoKey === $key) {
            return self::$memo;
        }
        $marker = $this->markerFile();
        if (is_file($marker) && time() - (int) @filemtime($marker) < self::REMEMBER_SECONDS
            && trim((string) @file_get_contents($marker)) === $key) {
            return $this->remember($key, []);
        }
        $this->ensureTable();
        $done = $this->app->db->pdo()->query('SELECT version FROM schema_migrations')->fetchAll(\PDO::FETCH_COLUMN);
        $pending = array_values(array_diff($files, $done));
        if ($pending) {
            @unlink($marker);
        } else {
            $dir = dirname($marker);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            @file_put_contents($marker, $key, LOCK_EX);
        }
        return $this->remember($key, $pending);
    }

    /** Forgets the remembered answer (after applying updates, and in tests). */
    public static function forget(?App $app = null): void
    {
        self::$memo = null;
        self::$memoKey = '';
        if ($app) {
            @unlink((new self($app))->markerFile());
        }
    }

    private function remember(string $key, array $pending): array
    {
        self::$memoKey = $key;
        return self::$memo = $pending;
    }

    /** The update files on disk and the database they are for: a different zip or database means ask again. */
    private function fingerprint(array $files): string
    {
        $db = $this->app->config['db'] ?? [];
        return hash('sha256', implode(',', $files) . '|' . ($db['host'] ?? '') . '|' . ($db['port'] ?? '') . '|' . ($db['name'] ?? $db['dbname'] ?? ''));
    }

    private function markerFile(): string
    {
        return $this->app->storage('cache/no-updates-waiting.txt');
    }

    /** @return string[] versions applied now */
    public function run(): array
    {
        // Whole-table conversions (update 093) can take a while on the server: no 30-second cut-off part way.
        @set_time_limit(600);
        self::forget($this->app);
        $applied = [];
        $pdo = $this->app->db->pdo();
        foreach ($this->pending() as $version) {
            $sql = (string) file_get_contents($this->app->root . "/migrations/$version.sql");
            foreach (preg_split('/^\s*;;\s*$/m', $sql) as $statement) {
                $statement = trim(preg_replace('/;\s*$/', '', trim($statement)));
                $withoutComments = trim(preg_replace('/^--[^\n]*$/m', '', $statement));
                if ($withoutComments === '') {
                    continue;
                }
                $pdo->exec($statement);
            }
            $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
            $applied[] = $version;
        }
        self::forget($this->app);
        return $applied;
    }

    public function isInstalled(): bool
    {
        try {
            return (bool) $this->app->db->pdo()->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    private function available(): array
    {
        $files = glob($this->app->root . '/migrations/*.sql') ?: [];
        sort($files);
        return array_map(fn ($f) => basename($f, '.sql'), $files);
    }

    private function ensureTable(): void
    {
        $this->app->db->pdo()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(100) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB');
    }
}
