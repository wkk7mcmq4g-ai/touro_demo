<?php

namespace App\Mcp;

/**
 * Checks a query the assistant wants to run (one SELECT, nothing that writes, locks, reads files or
 * renames hidden columns) and masks what comes back. The database adds two more locks: the query
 * runs in a READ ONLY transaction with a time limit (DatabaseTools::runSql).
 */
class SqlGuard
{
    public const HIDDEN = '[hidden]';

    /** Words that may not appear outside quotes. */
    private const FORBIDDEN = [
        'union', 'intersect', 'except', 'into', 'outfile', 'dumpfile', 'load_file', 'update', 'lock',
        'sleep', 'benchmark', 'get_lock', 'release_lock', 'release_all_locks', 'is_free_lock', 'is_used_lock',
        'master_pos_wait', 'sys_exec', 'sys_eval', 'procedure',
        // other schemas: the server's own user table, and the host's other databases (see check())
        'mysql', 'performance_schema', 'sys',
    ];

    /**
     * The query without comments and string contents, or an error message for the assistant.
     *
     * @param  list<string>  $otherDatabases  databases on the server other than the app's own
     * @return array{ok: bool, sql?: string, error?: string}
     */
    public static function check(string $sql, array $otherDatabases = []): array
    {
        $sql = trim($sql);
        $sql = rtrim($sql, "; \t\r\n");
        if ($sql === '') {
            return ['ok' => false, 'error' => 'Empty query.'];
        }

        $bare = self::strip($sql);
        if ($bare === null) {
            return ['ok' => false, 'error' => 'Comments and unclosed quotes are not allowed.'];
        }
        if (str_contains($bare, ';')) {
            return ['ok' => false, 'error' => 'One statement only.'];
        }
        if (! preg_match('/^\s*\(*\s*(select|with)\b/i', $bare)) {
            return ['ok' => false, 'error' => 'Only SELECT (or WITH … SELECT) queries are allowed.'];
        }

        preg_match_all('/[A-Za-z_][A-Za-z0-9_$]*/', $bare, $m);
        $words = array_map('strtolower', $m[0]);

        foreach (self::FORBIDDEN as $word) {
            if (in_array($word, $words, true)) {
                return ['ok' => false, 'error' => 'Not allowed: '.strtoupper($word).'. Read-only SELECT queries only (no UNION/INTO/locks).'];
            }
        }
        // A CTE with a column list (WITH x(a, b) AS …) would rename hidden columns.
        // So would a column list on a derived table (… AS d(a, b)).
        if (preg_match('/[A-Za-z0-9_]\s*\([^()]*\)\s*as\s*\(/i', $bare) || preg_match('/\bas\s+(?!(?:decimal|dec|numeric|char|nchar|varchar|binary|varbinary|double|float|real|datetime|time|timestamp|int|integer|signed|unsigned)\b)[A-Za-z0-9_]+\s*\(/i', $bare)) {
            return ['ok' => false, 'error' => 'Column lists on a CTE or derived table (name(a, b)) are not allowed; alias inside the SELECT instead.'];
        }
        $others = array_values(array_intersect(array_map('strtolower', $otherDatabases), $words));
        if ($others !== []) {
            return ['ok' => false, 'error' => 'Only this app\'s database can be read.'];
        }

        $hidden = array_map('strtolower', self::hiddenColumns());
        $used = array_values(array_intersect($hidden, $words));
        if ($used !== []) {
            return ['ok' => false, 'error' => 'These columns hold personal data and are hidden; leave them out of the query: '.implode(', ', self::original($used, self::hiddenColumns())).'.'];
        }
        $blocked = array_values(array_intersect(array_map('strtolower', self::blockedTables()), $words));
        if ($blocked !== []) {
            return ['ok' => false, 'error' => 'Not available: '.implode(', ', self::original($blocked, self::blockedTables())).'.'];
        }

        return ['ok' => true, 'sql' => $sql];
    }

    /**
     * The query with string contents emptied and `identifiers` unquoted, so words can be checked;
     * null for comments (they can hide executable code: /*! … *\/) or an unclosed quote.
     */
    public static function strip(string $sql): ?string
    {
        $out = '';
        $n = strlen($sql);
        for ($i = 0; $i < $n; $i++) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($c === '#' || ($c === '/' && $next === '*') || ($c === '-' && $next === '-')) {
                return null;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                $text = '';
                $closed = false;
                while ($j < $n) {
                    if ($sql[$j] === '\\' && $c !== '`') {
                        $j += 2;

                        continue;
                    }
                    if ($sql[$j] === $c) {
                        if (($sql[$j + 1] ?? '') === $c) {
                            $text .= $c;
                            $j += 2;

                            continue;
                        }
                        $closed = true;
                        break;
                    }
                    $text .= $sql[$j];
                    $j++;
                }
                if (! $closed) {
                    return null;
                }
                // Identifiers are checked like bare words; strings are only data.
                $out .= $c === '`' ? ' '.$text.' ' : " '' ";
                $i = $j;

                continue;
            }
            $out .= $c;
        }

        return $out;
    }

    /** A cell as the assistant may see it. */
    public static function mask(string $column, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (self::isHidden($column)) {
            return $value === '' ? '' : self::HIDDEN;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (! mb_check_encoding($value, 'UTF-8')) {
            return '[binary '.strlen($value).' bytes]';
        }
        $value = self::scrub($value);
        $max = (int) config('mcp.max_text', 1000);

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max).'…' : $value;
    }

    /** Phone numbers (10+ digits) and e-mail addresses inside free text. */
    public static function scrub(string $text): string
    {
        $text = (string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[email]', $text);

        return (string) preg_replace_callback('/(?<![\w])\+?\d[\d ]{8,}\d(?![\w])/u', function (array $m): string {
            return strlen(preg_replace('/\D/', '', $m[0])) >= 10 ? '[phone]' : $m[0];
        }, $text);
    }

    public static function isHidden(string $column): bool
    {
        return in_array(strtolower($column), array_map('strtolower', self::hiddenColumns()), true);
    }

    public static function isBlocked(string $table): bool
    {
        return in_array(strtolower($table), array_map('strtolower', self::blockedTables()), true);
    }

    /** @return list<string> */
    public static function hiddenColumns(): array
    {
        return array_values((array) config('mcp.hidden_columns', []));
    }

    /** @return list<string> */
    public static function blockedTables(): array
    {
        return array_values((array) config('mcp.blocked_tables', []));
    }

    /** @return list<string> the configured spelling of lower-cased names */
    private static function original(array $lower, array $names): array
    {
        return array_values(array_filter($names, fn (string $n): bool => in_array(strtolower($n), $lower, true)));
    }
}
