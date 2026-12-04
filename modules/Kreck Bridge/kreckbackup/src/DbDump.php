<?php
namespace Kreck\Backup;

class DbDump
{
    public static function tools(): array
    {
        return ['mysql' => Util::which('mariadb-dump') ?: Util::which('mysqldump'), 'pgsql' => Util::which('pg_dump')];
    }

    /** @return array{ok:bool,method:string,note:string} */
    public static function available(array $info): array
    {
        $t = self::tools();
        if (($info['type'] ?? '') === 'pgsql') return $t['pgsql'] ? ['ok' => true, 'method' => 'pg_dump', 'note' => 'pg_dump found'] : ['ok' => false, 'method' => '', 'note' => 'PostgreSQL needs the pg_dump program installed on the server.'];
        if (($info['type'] ?? '') !== 'mysql') return ['ok' => false, 'method' => '', 'note' => 'This database type is not supported by the built-in backup.'];
        if ($t['mysql']) return ['ok' => true, 'method' => basename($t['mysql']), 'note' => basename($t['mysql']) . ' found'];
        return ['ok' => true, 'method' => 'php', 'note' => 'No dump program found — the slower built-in PHP dump will be used.'];
    }

    /** Write a gzip SQL dump to $out. Returns ['method'=>..,'bytes'=>..]. */
    public static function dump(Host $h, string $out, ?callable $tick = null): array
    {
        $i = $h->dbInfo(); $t = self::tools();
        if ($i['type'] === 'pgsql') { if (!$t['pgsql']) throw new \RuntimeException('pg_dump is not installed.'); return self::viaPgDump($h, $out, $t['pgsql']); }
        if ($i['type'] !== 'mysql') throw new \RuntimeException('Unsupported database type: ' . $i['type']);
        if ($t['mysql']) { try { return self::viaMysqldump($h, $out, $t['mysql']); } catch (\Throwable $e) { $h->log('warning', 'Dump program failed (' . Util::redact($e->getMessage()) . '); using the built-in PHP dump.'); @unlink($out); } }
        return self::viaPdo($h, $out, $tick);
    }

    private static function stream(array $cmd, array $env, string $out): array
    {
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + Util::cleanEnv());
        if (!is_resource($p)) throw new \RuntimeException('Could not start the dump program.');
        $gz = gzopen($out, 'wb6'); stream_set_blocking($pipes[2], false); $err = '';
        while (!feof($pipes[1])) { $b = fread($pipes[1], 262144); if ($b !== false && $b !== '') gzwrite($gz, $b); $err .= (string) stream_get_contents($pipes[2]); }
        $err .= (string) stream_get_contents($pipes[2]); gzclose($gz); fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
        if ($code !== 0) throw new \RuntimeException('exit code ' . $code . ': ' . trim(substr($err, 0, 400)));
        return ['bytes' => filesize($out)];
    }

    private static function viaMysqldump(Host $h, string $out, string $bin): array
    {
        $i = $h->dbInfo(); $cnf = Util::tmpFile(dirname($out), 'my'); 
        $lines = ['[client]', 'user="' . addcslashes($i['user'], '"\\') . '"', 'password="' . addcslashes($i['pass'], '"\\') . '"'];
        if (!empty($i['socket']) && $i['socket'] !== '1') $lines[] = 'socket="' . $i['socket'] . '"'; else { $lines[] = 'host="' . $i['host'] . '"'; if (!empty($i['port'])) $lines[] = 'port=' . (int) $i['port']; }
        file_put_contents($cnf, implode("\n", $lines) . "\n");
        try {
            $ver = Util::run([$bin, '--version']); $maria = stripos($ver['out'], 'mariadb') !== false;
            $cmd = [$bin, '--defaults-extra-file=' . $cnf, '--single-transaction', '--quick', '--routines', '--triggers', '--events', '--default-character-set=utf8mb4'];
            if (!$maria) { $cmd[] = '--no-tablespaces'; $cmd[] = '--set-gtid-purged=OFF'; }
            $cmd[] = '--'; $cmd[] = $i['name'];
            $r = self::stream($cmd, [], $out);
        } finally { @unlink($cnf); }
        return ['method' => basename($bin)] + $r;
    }

    private static function viaPgDump(Host $h, string $out, string $bin): array
    {
        $i = $h->dbInfo(); $cmd = [$bin, '--no-owner', '--clean', '--if-exists', '-h', $i['host'] ?: 'localhost', '-U', $i['user']]; if (!empty($i['port'])) { $cmd[] = '-p'; $cmd[] = (string) $i['port']; }
        $cmd[] = $i['name']; return ['method' => 'pg_dump'] + self::stream($cmd, ['PGPASSWORD' => $i['pass']], $out);
    }

    /** Pure-PHP fallback: tables, views, triggers, routines; extended INSERTs; binary-safe. */
    public static function viaPdo(Host $h, string $out, ?callable $tick = null): array
    {
        $pdo = $h->dbPdo(); $pdo->exec('SET NAMES utf8mb4'); $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $gz = gzopen($out, 'wb6'); $w = function ($s) use ($gz) { gzwrite($gz, $s); };
        $w("-- KRECK PHP dump " . gmdate('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        $tables = []; $views = [];
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM) as $r) { if (strtoupper($r[1]) === 'VIEW') $views[] = $r[0]; else $tables[] = $r[0]; }
        $n = 0;
        foreach ($tables as $t) {
            $q = '`' . str_replace('`', '``', $t) . '`'; $c = $pdo->query('SHOW CREATE TABLE ' . $q)->fetch(\PDO::FETCH_NUM);
            $w("DROP TABLE IF EXISTS $q;\n" . $c[1] . ";\n\n");
            $bits = []; foreach ($pdo->query('SHOW COLUMNS FROM ' . $q)->fetchAll(\PDO::FETCH_NUM) as $ci => $cr) $bits[$ci] = stripos((string) $cr[1], 'bit(') === 0;
            $st = $pdo->query('SELECT * FROM ' . $q); $cols = null; $bin = []; $num = []; $batch = []; $size = 0;
            while ($row = $st->fetch(\PDO::FETCH_NUM)) {
                if ($cols === null) { $cols = []; for ($i = 0, $m = $st->columnCount(); $i < $m; $i++) { $cm = $st->getColumnMeta($i); $cols[] = '`' . str_replace('`', '``', $cm['name']) . '`'; $fl = $cm['flags'] ?? []; $bin[$i] = in_array('blob', $fl, true) && in_array('binary', $fl, true) || (($cm['native_type'] ?? '') === 'BLOB' && ($cm['len'] ?? 0) > 0 && in_array('binary', $fl, true)); $num[$i] = in_array($cm['native_type'] ?? '', ['LONG', 'LONGLONG', 'SHORT', 'TINY', 'INT24', 'NEWDECIMAL', 'FLOAT', 'DOUBLE', 'YEAR'], true); } }
                $vals = [];
                foreach ($row as $i => $v) $vals[] = $v === null ? 'NULL' : (!empty($bits[$i]) ? (ctype_digit((string) $v) ? (string) (int) $v : '0x' . bin2hex($v)) : ($bin[$i] && $v !== '' ? '0x' . bin2hex($v) : ($num[$i] && is_numeric($v) ? (string) $v : $pdo->quote($v))));
                $line = '(' . implode(',', $vals) . ')'; $batch[] = $line; $size += strlen($line);
                if ($size > 900000) { $w("INSERT INTO $q (" . implode(',', $cols) . ") VALUES\n" . implode(",\n", $batch) . ";\n"); $batch = []; $size = 0; }
                if ((++$n & 4095) === 0 && $tick) $tick();
            }
            if ($batch) $w("INSERT INTO $q (" . implode(',', $cols) . ") VALUES\n" . implode(",\n", $batch) . ";\n");
            $w("\n");
        }
        foreach ($views as $v) { $q = '`' . str_replace('`', '``', $v) . '`'; $c = $pdo->query('SHOW CREATE VIEW ' . $q)->fetch(\PDO::FETCH_NUM); $w("DROP VIEW IF EXISTS $q;\n" . $c[1] . ";\n\n"); }
        try { foreach ($pdo->query('SHOW TRIGGERS')->fetchAll(\PDO::FETCH_ASSOC) as $tr) { $c = $pdo->query('SHOW CREATE TRIGGER `' . str_replace('`', '``', $tr['Trigger']) . '`')->fetch(\PDO::FETCH_ASSOC); $w("DELIMITER ;;\n" . preg_replace('~DEFINER=`[^`]*`@`[^`]*`\s*~', '', $c['SQL Original Statement']) . ";;\nDELIMITER ;\n\n"); } } catch (\Throwable $e) {}
        $w("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- end\n"); gzclose($gz);
        return ['method' => 'php', 'bytes' => filesize($out)];
    }
}
