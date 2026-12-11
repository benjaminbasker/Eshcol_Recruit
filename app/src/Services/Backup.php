<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Encrypted backups, free.
 *
 * - Database: exported nightly to a compressed SQL file, encrypted (AES-256-GCM),
 *   kept locally (last 7) and copied to Cloudflare R2 when configured.
 * - CV files: each new file is encrypted and copied to R2 once (files never change).
 *   Deleting a candidate also deletes their copies there.
 * - Job descriptions, company profiles and client logos (storage/docs, storage/logos):
 *   same, copied once each; when one is replaced or removed here, its copy there goes too.
 *
 * Encryption is in 1 MB chunks so large databases never need much memory. Each chunk
 * is authenticated with its position, and the last chunk is marked, so a reordered or
 * cut-off file is rejected on restore. Without the key, a backup is unreadable:
 * the key must also be kept somewhere safe away from the server.
 */
final class Backup
{
    private const MAGIC = "ESHBK1\n";
    private const CHUNK = 1048576;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Off-site storage, if set up. Either Cloudflare R2:
     *   'r2' => ['account_id' => ..., 'bucket' => ..., 'access_key' => ..., 'secret_key' => ...]
     * or any S3-compatible store such as Backblaze B2:
     *   's3' => ['endpoint' => 'https://s3.us-west-004.backblazeb2.com', 'region' => 'us-west-004', 'bucket' => ..., 'access_key' => ..., 'secret_key' => ...]
     */
    public static function remote(App $app): ?S3Client
    {
        $r = $app->config['backup']['r2'] ?? null;
        if ($r && !empty($r['account_id']) && !empty($r['access_key']) && !empty($r['secret_key']) && !empty($r['bucket'])) {
            return S3Client::forR2($r['account_id'], $r['bucket'], $r['access_key'], $r['secret_key']);
        }
        // Saved through Settings › System (encrypted in the database).
        $saved = json_decode((string) \Eshcol\Ats\Secrets::get($app, 'backup_r2'), true);
        if (is_array($saved) && !empty($saved['account_id']) && !empty($saved['access_key']) && !empty($saved['secret_key']) && !empty($saved['bucket'])) {
            return S3Client::forR2($saved['account_id'], $saved['bucket'], $saved['access_key'], $saved['secret_key']);
        }
        $s = $app->config['backup']['s3'] ?? null;
        if ($s && !empty($s['endpoint']) && !empty($s['region']) && !empty($s['access_key']) && !empty($s['secret_key']) && !empty($s['bucket'])) {
            return new S3Client(rtrim($s['endpoint'], '/'), $s['bucket'], $s['access_key'], $s['secret_key'], $s['region']);
        }
        return null;
    }

    public static function cvKey(string $sha, string $ext): string
    {
        return "cv/$sha.$ext.enc";
    }

    /** Nightly: database export, encrypted, kept locally and copied off-site. */
    public function runDatabase(): string
    {
        $dir = $this->app->storage('backups');
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $name = 'db-' . date('Ymd-His') . '.sql.gz';
        $plain = "$dir/$name";
        $enc = "$plain.enc";
        try {
            $this->dumpDatabase($plain);
            $this->encryptFile($plain, $enc);
        } finally {
            @unlink($plain);
        }
        if ($remote = self::remote($this->app)) {
            $remote->put("db/$name.enc", (string) file_get_contents($enc));
        }
        $old = glob("$dir/db-*.sql.gz.enc") ?: [];
        rsort($old);
        foreach (array_slice($old, 7) as $f) {
            @unlink($f);
        }
        $this->set('backup_last_ok', date('Y-m-d H:i:s'));
        return $enc;
    }

    /** Copies CV files not yet backed up to R2. Returns how many were sent. */
    public function syncCvs(int $limit = 200): int
    {
        $remote = self::remote($this->app);
        if (!$remote) {
            return 0;
        }
        $db = $this->app->db;
        $n = 0;
        foreach ($db->all('SELECT id, sha256, ext, storage_path FROM cv_files WHERE backed_up_at IS NULL ORDER BY id LIMIT ' . (int) $limit) as $f) {
            $src = $this->app->storage($f['storage_path']);
            if (!is_file($src)) {
                continue;
            }
            $tmp = $this->app->storage('uploads-tmp/' . bin2hex(random_bytes(8)));
            try {
                $this->encryptFile($src, $tmp);
                $remote->put(self::cvKey($f['sha256'], $f['ext']), (string) file_get_contents($tmp));
                $db->run('UPDATE cv_files SET backed_up_at = NOW() WHERE id = ?', [$f['id']]);
                $n++;
            } finally {
                @unlink($tmp);
            }
        }
        return $n;
    }

    /** Folders of uploaded documents and logos that are copied off-site. */
    public const FILE_DIRS = ['docs', 'logos'];

    public static function fileKey(string $rel): string
    {
        return "files/$rel.enc";
    }

    /**
     * Copies job descriptions, company profiles and logos not yet sent, and removes
     * the off-site copy of any that were deleted here. Their names never change
     * (a new upload gets a new name), so a list of what was sent is all we need.
     * Returns [copied, removed]. $remote is for tests; normally the configured store.
     */
    /**
     * Deletes off-site copies listed in remote_deletions (all, or just $only), crossing each off when the store confirms.
     * Never throws. Returns how many were deleted. $remote is for tests; normally the configured store.
     */
    public function retryDeletions(?array $only = null, ?object $remote = null): int
    {
        $remote ??= self::remote($this->app);
        if (!$remote) {
            return 0;
        }
        $db = $this->app->db;
        $rows = $only === null
            ? $db->all('SELECT id, remote_key FROM remote_deletions ORDER BY id LIMIT 500')
            : ($only ? $db->all('SELECT id, remote_key FROM remote_deletions WHERE remote_key IN (' . implode(',', array_fill(0, count($only), '?')) . ')', array_values($only)) : []);
        $done = 0;
        foreach ($rows as $r) {
            try {
                $remote->delete((string) $r['remote_key']);
                $db->run('DELETE FROM remote_deletions WHERE id = ?', [$r['id']]);
                $done++;
            } catch (\Throwable $e) {
                $db->run('UPDATE remote_deletions SET tries = tries + 1, last_error = ?, last_try_at = NOW() WHERE id = ?', [mb_substr($e->getMessage(), 0, 250), $r['id']]);
            }
        }
        return $done;
    }

    public function syncFiles(int $limit = 500, ?object $remote = null): array
    {
        $remote ??= self::remote($this->app);
        if (!$remote) {
            return [0, 0];
        }
        $sent = json_decode((string) $this->app->setting('backup_files_sent'), true);
        $sent = is_array($sent) ? array_fill_keys($sent, true) : [];
        $here = [];
        foreach (self::FILE_DIRS as $dir) {
            foreach (glob($this->app->storage($dir) . '/*') ?: [] as $path) {
                if (is_file($path) && !str_starts_with(basename($path), '.')) {
                    $here["$dir/" . basename($path)] = $path;
                }
            }
        }
        [$copied, $removed] = [0, 0];
        try {
            foreach ($here as $rel => $path) {
                if (isset($sent[$rel]) || $copied >= $limit) {
                    continue;
                }
                $tmp = $this->app->storage('uploads-tmp/' . bin2hex(random_bytes(8)));
                try {
                    $this->encryptFile($path, $tmp);
                    $remote->put(self::fileKey($rel), (string) file_get_contents($tmp));
                    $sent[$rel] = true;
                    $copied++;
                } finally {
                    @unlink($tmp);
                }
            }
            foreach (array_keys($sent) as $rel) {
                if (!isset($here[$rel])) {
                    $remote->delete(self::fileKey($rel));
                    unset($sent[$rel]);
                    $removed++;
                }
            }
        } finally {
            // Saved even after a failure part-way, so finished copies aren't sent again.
            $this->set('backup_files_sent', json_encode(array_keys($sent), JSON_UNESCAPED_SLASHES));
        }
        return [$copied, $removed];
    }

    /** Streams every table to a gzip'd SQL file, without holding it all in memory. */
    public function dumpDatabase(string $target): void
    {
        // 10 Dec 2026: the copy before an update failed with "MySQL server has gone away" (the shared server drops a
        // connection that waits too long). Tried a second time, from the start, on a fresh connection.
        try {
            $this->dumpOnce($target);
        } catch (\PDOException $e) {
            if (!self::lostConnection($e)) {
                throw $e;
            }
            sleep(2);
            $this->dumpOnce($target);
        }
    }

    public static function lostConnection(\Throwable $e): bool
    {
        return (bool) preg_match('/\b(2006|2013)\b|gone away|Lost connection/i', $e->getMessage());
    }

    private function dumpOnce(string $target): void
    {
        // Audit R3 (16 Nov 2026): every table is read from one frozen moment (all tables are InnoDB), on a connection of its
        // own, so the app keeps working while the copy is made and a restore never has half of a change.
        $cfg = $this->app->config['db'];
        $pdo = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'] ?? 3306, $cfg['name']),
            $cfg['user'], $cfg['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("SET time_zone = '+05:30'");
        // Long enough for the largest table on a slow day (the server's defaults are a minute or less).
        foreach (['net_write_timeout' => 600, 'net_read_timeout' => 600, 'wait_timeout' => 900] as $k => $v) {
            try {
                $pdo->exec("SET SESSION $k = $v");
            } catch (\PDOException) {
                // not allowed on this server: the short page reads below don't depend on it
            }
        }
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $gz = gzopen($target, 'wb6');
        try {
            $this->dumpTables($pdo, $gz);
        } finally {
            $pdo->inTransaction() && $pdo->rollBack();
            gzclose($gz);
        }
    }

    /**
     * Tables copied as structure only (11 Dec 2026): the list of places in India is loaded from a file in the zip, so a
     * restore gets it back by itself (Localities::loadDue reloads an empty list). At 450,000 rows it made the copy
     * before an update run past the server's limit.
     */
    public const STRUCTURE_ONLY = ['localities', 'localities_next', 'localities_old'];

    /** @param resource $gz */
    private function dumpTables(\PDO $pdo, $gz): void
    {
        gzwrite($gz, "-- Eshcol Recruit backup " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(\PDO::FETCH_NUM)[1];
            gzwrite($gz, "\nDROP TABLE IF EXISTS `$t`;\n$create;\n");
            if (in_array($t, self::STRUCTURE_ONLY, true)) {
                continue;
            }
            // Read in pages of 500 rows, in key order, all from the same frozen moment (10 Dec 2026): no connection is
            // left waiting on a half-read table while the copy is compressed and written.
            $keys = $pdo->query("SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'")->fetchAll(\PDO::FETCH_ASSOC);
            usort($keys, fn ($a, $b) => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
            $order = $keys ? ' ORDER BY ' . implode(',', array_map(fn ($k) => '`' . $k['Column_name'] . '`', $keys)) : '';
            // A single-column key pages on "after the last one" (11 Dec 2026): OFFSET re-reads every earlier row, so a
            // large table got slower page by page (the audit trail has 170,000 rows).
            $pk = count($keys) === 1 ? (string) $keys[0]['Column_name'] : null;
            $last = null;
            $cols = null;
            for ($off = 0; ; $off += 500) {
                if ($pk !== null) {
                    $st = $pdo->prepare("SELECT * FROM `$t`" . ($last === null ? '' : " WHERE `$pk` > ?") . " ORDER BY `$pk` LIMIT 500");
                    $st->execute($last === null ? [] : [$last]);
                    $page = $st->fetchAll(\PDO::FETCH_ASSOC);
                    $last = $page ? end($page)[$pk] : $last;
                } else {
                    $page = $pdo->query("SELECT * FROM `$t`$order LIMIT 500 OFFSET $off")->fetchAll(\PDO::FETCH_ASSOC);
                }
                if (!$page) {
                    break;
                }
                foreach (array_chunk($page, 200) as $chunk) {
                    $cols ??= '`' . implode('`,`', array_keys($chunk[0])) . '`';
                    $vals = array_map(fn ($row) => '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')', $chunk);
                    gzwrite($gz, "INSERT INTO `$t` ($cols) VALUES\n" . implode(",\n", $vals) . ";\n");
                }
                if (count($page) < 500) {
                    break;
                }
            }
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    }

    /** Restores a decrypted dump into the given database name (must already exist). */
    public function restore(string $encFile, string $dbName): int
    {
        $plain = $this->app->storage('uploads-tmp/restore-' . bin2hex(random_bytes(6)) . '.sql.gz');
        $this->decryptFile($encFile, $plain);
        $cfg = $this->app->config['db'];
        $pdo = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'] ?? 3306, $dbName),
            $cfg['user'], $cfg['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $gz = gzopen($plain, 'rb');
        $stmt = '';
        $n = 0;
        try {
            while (($line = gzgets($gz)) !== false) {
                if ($stmt === '' && str_starts_with($line, '--')) {
                    continue;
                }
                $stmt .= $line;
                if (str_ends_with(rtrim($line, "\r\n"), ';')) {
                    $pdo->exec($stmt);
                    $stmt = '';
                    $n++;
                }
            }
        } finally {
            gzclose($gz);
            @unlink($plain);
        }
        return $n;
    }

    public function encryptFile(string $in, string $out): void
    {
        $key = $this->key();
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        fwrite($dst, self::MAGIC);
        $i = 0;
        $chunk = fread($src, self::CHUNK);
        do {
            $next = feof($src) ? '' : fread($src, self::CHUNK);
            $last = $next === '' || $next === false;
            $iv = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt((string) $chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('N', $i) . ($last ? 'L' : 'M'));
            fwrite($dst, pack('N', strlen($ct)) . $iv . $tag . $ct);
            $chunk = $next;
            $i++;
        } while (!$last);
        fclose($src);
        fclose($dst);
    }

    public function decryptFile(string $in, string $out, ?string $keyHex = null): void
    {
        $key = $keyHex !== null ? hex2bin($keyHex) : $this->key();
        $src = fopen($in, 'rb');
        if (fread($src, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new \RuntimeException('Not an Eshcol backup file.');
        }
        $dst = fopen($out, 'wb');
        $i = 0;
        $sawLast = false;
        while (!feof($src) && ($len = fread($src, 4)) !== '' && $len !== false) {
            if ($sawLast) {
                throw new \RuntimeException('Backup file has extra data after its end.');
            }
            $n = unpack('N', $len)[1];
            $iv = fread($src, 12);
            $tag = fread($src, 16);
            $ct = $n > 0 ? fread($src, $n) : '';
            $pt = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('N', $i) . 'L');
            if ($pt !== false) {
                $sawLast = true;
            } else {
                $pt = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('N', $i) . 'M');
            }
            if ($pt === false) {
                throw new \RuntimeException('Backup is damaged, or the key is wrong.');
            }
            fwrite($dst, $pt);
            $i++;
        }
        fclose($src);
        fclose($dst);
        if (!$sawLast) {
            throw new \RuntimeException('Backup file is incomplete (it was cut off).');
        }
    }

    private function key(): string
    {
        $hex = (string) ($this->app->config['backup']['key'] ?? '');
        if (!preg_match('/^[0-9a-f]{64}$/', $hex)) {
            throw new \RuntimeException('Backup key missing from the config file.');
        }
        return hex2bin($hex);
    }

    private function set(string $k, string $v): void
    {
        $this->app->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
    }
}
