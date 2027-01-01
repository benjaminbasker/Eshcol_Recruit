<?php
/**
 * Runs the suites side by side for tests/run.php --parts=N (1 Jan 2027). Each part has its own copy of the local test
 * database, on a throwaway database server in the temp folder, and its own storage folder, so no suite can see another's
 * rows or files. Made fresh each time and removed at the end; the test database itself is only read. LOCAL ONLY.
 */
declare(strict_types=1);

/** @param list<string> $files @param callable(string, string, int, float): void $done @return void */
function ats_run_parts(array $files, int $parts, callable $done): void
{
    $ats = dirname(__DIR__, 2);
    $cfg = require "$ats/config.local.php";
    if (($cfg['app']['env'] ?? '') !== 'local') {
        exit("Local only.\n");
    }
    $db = $cfg['db'];
    $bin = "$ats/tools/mariadb-11.4.13-winx64/bin";
    $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/ats-parts-' . getmypid();
    $win = fn (string $p): string => str_replace('/', '\\', $p);
    $t0 = microtime(true);
    // A second, throwaway database server on the fast drive: the test database itself is only read.
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $server = null;
    $connect = fn (): PDO => new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", 'root', $cfg['db_root_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    register_shutdown_function(function () use (&$server, $connect, $dir): void {
        if ($server) {
            try {
                $connect()->exec('SHUTDOWN');
            } catch (Throwable) {
                // gone already
            }
            for ($i = 0; $i < 100 && proc_get_status($server)['running']; $i++) {
                usleep(100000);
            }
            proc_get_status($server)['running'] && proc_terminate($server);
            proc_close($server);
        }
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }
    });
    mkdir($dir);
    $log = fn (string $n): array => [['file', 'NUL', 'r'], ['file', "$dir/$n.txt", 'w'], ['file', "$dir/$n.txt", 'a']];
    $fail = fn (string $what, string $n) => exit("$what " . substr((string) @file_get_contents("$dir/$n.txt"), -600) . "\n");
    $x = null;
    $rc = proc_close(proc_open([$win("$bin/mariadb-install-db.exe"), '--datadir=' . $win("$dir/data")], $log('install'), $x));
    $rc !== 0 && $fail('The test server could not be set up.', 'install');
    // Started without passwords for a moment, on this PC only, to add the same two accounts.
    $server = proc_open([$win("$bin/mariadbd.exe"), '--no-defaults', "--datadir=$dir/data", "--port=$port", '--bind-address=127.0.0.1', '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci',
        '--innodb-flush-log-at-trx-commit=0', '--innodb-doublewrite=0', '--innodb-buffer-pool-size=192M', '--console'], $log('server'), $x, null, null, ['bypass_shell' => true]);
    $first = null;
    for ($i = 0; $i < 100 && !$first; $i++) {
        usleep(200000);
        try {
            $first = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (PDOException) {
            // not up yet
        }
    }
    $first || $fail('The test server did not start.', 'server');
    foreach (['localhost', '127.0.0.1'] as $h) {
        $first->exec("CREATE USER '{$db['user']}'@'$h' IDENTIFIED BY " . $first->quote($db['pass']));
        $first->exec("GRANT ALL PRIVILEGES ON *.* TO '{$db['user']}'@'$h'");
    }
    $first->exec("ALTER USER 'root'@'localhost' IDENTIFIED BY " . $first->quote($cfg['db_root_pass']));
    $root = $connect();
    putenv('MYSQL_PWD=' . $cfg['db_root_pass']);
    $at = fn (string $h, int $p): array => ['--no-defaults', '--skip-ssl-verify-server-cert', '-h', $h, '-P', (string) $p, '-u', 'root', '--default-character-set=utf8mb4'];
    $dump = "$dir/copy.sql";
    $rc = proc_close(proc_open([$win("$bin/mariadb-dump.exe"), ...$at($db['host'], (int) $db['port']), '--single-transaction', '--routines', '--triggers', '--result-file=' . $win($dump), $db['name']], $log('dump'), $x));
    $rc !== 0 && $fail('The test database could not be copied.', 'dump');
    $load = [];
    $slots = [];
    for ($i = 1; $i <= $parts; $i++) {
        $name = "{$db['name']}_part$i";
        $slots[$i] = $name;
        $root->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        // Points at the real local settings, so no password is written here.
        file_put_contents("$dir/part$i.php", "<?php\n\$c = require " . var_export("$ats/config.local.php", true) . ";\n\$c['db'] = ['host' => '127.0.0.1', 'port' => $port, 'name' => '$name'] + \$c['db'];\n\$c['app']['storage'] = '$dir/storage$i';\nreturn \$c;\n");
        mkdir("$dir/storage$i/sessions", 0777, true);
        $io = $log("load$i");
        $io[0] = ['file', $dump, 'r'];
        $load[$i] = proc_open([$win("$bin/mariadb.exe"), ...$at('127.0.0.1', $port), $name], $io, $x);
    }
    foreach ($load as $i => $p) {
        proc_close($p) !== 0 && $fail("Copy $i of the test database failed.", "load$i");
    }
    putenv('MYSQL_PWD');
    printf("%d copies of the test database made in %.0f s.\n", $parts, microtime(true) - $t0);
    $busy = [];
    while ($files || $busy) {
        foreach (array_keys($slots) as $i) {
            if (!isset($busy[$i]) && $files) {
                $file = array_shift($files);
                $out = "$dir/out$i.txt";
                $busy[$i] = [$file, $out, microtime(true), proc_open([PHP_BINARY, $file], [['file', 'NUL', 'r'], ['file', $out, 'w'], ['file', $out, 'a']], $p, null,
                    ['ESHCOL_ATS_CONFIG' => "$dir/part$i.php"] + getenv())];
            }
        }
        usleep(100000);
        foreach ($busy as $i => [$file, $out, $t, $proc]) {
            $s = proc_get_status($proc);
            if (!$s['running']) {
                proc_close($proc);
                $done($file, (string) file_get_contents($out), $s['exitcode'], microtime(true) - $t);
                unset($busy[$i]);
            }
        }
    }
}
