<?php

namespace App\Mcp;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * The tools the assistant gets: list_tables, describe_table, run_sql. Everything is read only:
 * queries pass SqlGuard, run in a READ ONLY transaction with a time limit over their own
 * connection (optionally a SELECT-only MySQL user, MCP_DB_USERNAME), rows are streamed and cut at
 * max_rows, and hidden columns / phone numbers / e-mails / file contents are masked.
 */
class DatabaseTools
{
    public const CONNECTION = 'mcp';

    /** @return list<array{name: string, description: string, inputSchema: array, annotations: array}> */
    public static function definitions(): array
    {
        $readOnly = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $hidden = implode(', ', SqlGuard::hiddenColumns());

        return [
            [
                'name' => 'list_tables',
                'title' => 'List tables',
                'description' => 'Tables and views of the '.config('business.name').' transfers database (MariaDB), with approximate row counts and notes on the main ones. Start here.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'describe_table',
                'title' => 'Describe a table',
                'description' => 'Columns of one table or view: type, key, default, generated (calculated by the database) and whether it is hidden (personal data, cannot be queried).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['table' => ['type' => 'string', 'description' => 'Table or view name, e.g. transfers']],
                    'required' => ['table'],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'run_sql',
                'title' => 'Run a read-only SQL query',
                'description' => 'Run one SELECT (or WITH … SELECT) on the database (MariaDB syntax) and get the rows as JSON. '
                    .'Read only: no UNION, INTO, locks, comments or other databases. Empty text is stored as \'\' (not NULL), so test both. '
                    .'Personal data is hidden: do not name these columns ('.$hidden.'); with SELECT * they come back as "'.SqlGuard::HIDDEN.'". '
                    .'Phone numbers and e-mails inside text are replaced. Prefer aggregates (COUNT, SUM, GROUP BY) over long row lists; at most '.config('mcp.max_rows').' rows.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sql' => ['type' => 'string', 'description' => 'One SELECT statement'],
                        'max_rows' => ['type' => 'integer', 'description' => 'Rows to return (default '.config('mcp.default_rows').', at most '.config('mcp.max_rows').')', 'minimum' => 1, 'maximum' => (int) config('mcp.max_rows')],
                    ],
                    'required' => ['sql'],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'glossary',
                'title' => 'How the data works',
                'description' => 'What the columns and values mean in this business (job types, statuses, own vehicle vs partner, sales/income/receivables, documents to issue, which tables hold what). Read it before writing SQL.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
                'annotations' => $readOnly,
            ],
            ...ReportTools::definitions(),
        ];
    }

    /** The business glossary (resources/mcp/glossary.md, {business.*} filled in). */
    public static function glossary(): string
    {
        $text = (string) @file_get_contents(resource_path('mcp/glossary.md'));

        return (string) preg_replace_callback('/\{business\.([a-z_.]+)\}/', fn (array $m): string => (string) config('business.'.$m[1]), $text);
    }

    /**
     * @return array{ok: bool, data?: array, error?: string}
     */
    public static function call(string $name, array $arguments): array
    {
        try {
            return match ($name) {
                'list_tables' => ['ok' => true, 'data' => self::listTables()],
                'describe_table' => self::describeTable((string) ($arguments['table'] ?? '')),
                'run_sql' => self::runSql((string) ($arguments['sql'] ?? ''), (int) ($arguments['max_rows'] ?? config('mcp.default_rows'))),
                'glossary' => ['ok' => true, 'data' => ['glossary' => self::glossary()]],
                default => ReportTools::has($name) ? ReportTools::call($name, $arguments) : ['ok' => false, 'error' => 'Unknown tool: '.$name],
            };
        } finally {
            DB::purge(self::CONNECTION);
        }
    }

    public static function listTables(): array
    {
        $notes = (array) config('mcp.notes', []);
        $notesLower = array_change_key_case($notes);
        $rows = self::db()->select('SELECT TABLE_NAME AS name, TABLE_TYPE AS type, TABLE_ROWS AS rows_approx FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');

        $tables = [];
        foreach ($rows as $row) {
            if (SqlGuard::isBlocked($row->name)) {
                continue;
            }
            $tables[] = array_filter([
                'name' => $row->name,
                'type' => $row->type === 'VIEW' ? 'view' : 'table',
                'rows_approx' => $row->type === 'VIEW' ? null : (int) $row->rows_approx,
                'note' => $notesLower[strtolower($row->name)] ?? null,
            ], fn ($v) => $v !== null);
        }

        return ['tables' => $tables];
    }

    /** @return array{ok: bool, data?: array, error?: string} */
    public static function describeTable(string $table): array
    {
        $db = self::db();
        $found = $db->selectOne('SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?)', [trim($table, ' `')]);
        if (! $found || SqlGuard::isBlocked($found->name)) {
            return ['ok' => false, 'error' => 'No table or view called "'.$table.'". Use list_tables.'];
        }

        $columns = array_map(fn (object $c): array => array_filter([
            'name' => $c->COLUMN_NAME,
            'type' => $c->COLUMN_TYPE,
            'nullable' => $c->IS_NULLABLE === 'YES',
            'key' => $c->COLUMN_KEY ?: null,
            'default' => $c->COLUMN_DEFAULT,
            'generated' => str_contains(strtoupper((string) $c->EXTRA), 'GENERATED') ? true : null,
            'auto_increment' => str_contains((string) $c->EXTRA, 'auto_increment') ? true : null,
            'comment' => $c->COLUMN_COMMENT ?: null,
            'hidden' => SqlGuard::isHidden($c->COLUMN_NAME) ? true : null,
        ], fn ($v) => $v !== null), $db->select('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$found->name]));

        return ['ok' => true, 'data' => ['table' => $found->name, 'type' => $found->type === 'VIEW' ? 'view' : 'table', 'columns' => $columns]];
    }

    /** @return array{ok: bool, data?: array, error?: string} */
    public static function runSql(string $sql, int $maxRows): array
    {
        $db = self::db();
        $current = (string) $db->getDatabaseName();
        $others = array_values(array_filter(
            array_map(fn (object $r): string => (string) $r->Database, $db->select('SHOW DATABASES')),
            fn (string $name): bool => strcasecmp($name, $current) !== 0 && strcasecmp($name, 'information_schema') !== 0,
        ));

        $check = SqlGuard::check($sql, $others);
        if (! $check['ok']) {
            return $check;
        }
        $maxRows = max(1, min((int) config('mcp.max_rows'), $maxRows));
        $timeout = (int) config('mcp.timeout_seconds', 15);

        $pdo = $db->getPdo();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $pdo->exec('START TRANSACTION READ ONLY');
        $started = microtime(true);
        try {
            $statement = $pdo->query('SET STATEMENT max_statement_time='.$timeout.' FOR '.$check['sql']);
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); $i++) {
                $columns[] = (string) ($statement->getColumnMeta($i)['name'] ?? 'col'.$i);
            }
            $rows = [];
            $more = false;
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                if (count($rows) >= $maxRows) {
                    $more = true;
                    break;
                }
                $out = [];
                foreach ($row as $i => $value) {
                    $out[] = SqlGuard::mask($columns[$i], $value);
                }
                $rows[] = $out;
            }
            $statement->closeCursor();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => self::cleanError($e->getMessage())];
        } finally {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }

        return ['ok' => true, 'data' => array_filter([
            'columns' => $columns,
            'rows' => $rows,
            'row_count' => count($rows),
            'truncated' => $more ? 'More rows exist; showing the first '.$maxRows.'. Narrow the query or aggregate.' : null,
            'hidden_columns' => array_values(array_filter($columns, [SqlGuard::class, 'isHidden'])) ?: null,
            'transfer_links' => self::links($columns, $rows),
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ], fn ($v) => $v !== null)];
    }

    /** A link to each transfer in the rows, when a column is named TransferID. */
    private static function links(array $columns, array $rows): ?array
    {
        $index = null;
        foreach ($columns as $i => $column) {
            if (strcasecmp($column, 'TransferID') === 0) {
                $index = $i;
            }
        }
        if ($index === null) {
            return null;
        }
        $links = [];
        foreach ($rows as $row) {
            if (is_numeric($row[$index] ?? null) && count($links) < 200) {
                $links[(string) (int) $row[$index]] = ReportTools::transferUrl((int) $row[$index]);
            }
        }

        return $links ?: null;
    }

    /** The database error without connection details. */
    private static function cleanError(string $message): string
    {
        $message = (string) preg_replace('/\s*\(Connection: .*$/s', '', $message);
        $message = (string) preg_replace('/^SQLSTATE\[\w+\]: [^:]+: \d+ /', '', $message);

        return str_contains($message, 'max_statement_time') || str_contains($message, 'Query execution was interrupted')
            ? 'The query took longer than '.config('mcp.timeout_seconds').' s and was stopped. Narrow it (dates, LIMIT, indexed columns).'
            : $message;
    }

    /** Its own connection: the app's database, optionally as a SELECT-only user. */
    public static function db(): Connection
    {
        $default = config('database.default');
        $settings = config('database.connections.'.$default);
        if (filled(config('mcp.db_username'))) {
            $settings['username'] = config('mcp.db_username');
            $settings['password'] = config('mcp.db_password');
        }
        config(['database.connections.'.self::CONNECTION => $settings]);

        return DB::connection(self::CONNECTION);
    }
}
