<?php

namespace Tests\Feature;

use App\Mcp\DatabaseTools;
use App\Mcp\SqlGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** MCP at /mcp: read-only database tools for an AI assistant, behind a token, personal data hidden. */
class McpTest extends TestCase
{
    private const TOKEN = 'test-mcp-token-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mcp.token' => self::TOKEN]);
        $this->emptyTables(['transfers']);
        DB::table('transfers')->insert([
            'ImportDate' => Carbon::today(), 'TransferDate' => Carbon::today(), 'TransferTime' => '10:00', 'TransferType' => 'Arrival',
            'From' => 'Athens Airport', 'To' => 'Hotel Plaka', 'Status' => 'Pending', 'Pax' => 3, 'SalePrice' => 55,
            'PassengerName' => 'Maria Smith', 'LeadName' => 'John Smith', 'LeadPhone' => '+44 7700 900123', 'LesseeName' => '',
            'Notes' => 'Call 6944 123 456 or mail john@example.com on arrival, flight A3 650',
        ]);
    }

    private function rpc(string $method, array $params = [], ?string $token = self::TOKEN, int $id = 1): TestResponse
    {
        $this->flushHeaders();

        return $this->withHeaders($token === null ? [] : ['Authorization' => 'Bearer '.$token])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
    }

    private function tool(string $name, array $arguments = []): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments])->assertOk()->json('result');

        return ['error' => $result['isError'] ?? false, 'data' => json_decode($result['content'][0]['text'], true)];
    }

    public function test_off_without_a_token_and_closed_without_the_right_one(): void
    {
        config(['mcp.token' => '']);
        $this->rpc('initialize')->assertNotFound();

        config(['mcp.token' => self::TOKEN]);
        $this->rpc('initialize', [], null)->assertUnauthorized();
        $this->rpc('initialize', [], 'wrong')->assertUnauthorized();
        $this->rpc('initialize')->assertOk();
        // The token in the address, for apps that only take a URL.
        $this->postJson('/mcp/'.self::TOKEN, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk()->assertJsonPath('result', []);
        $this->get('/mcp/'.self::TOKEN)->assertStatus(405);
    }

    public function test_handshake_and_tool_list(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.capabilities.tools.listChanged', false);
        $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');
        $this->assertSame(['list_tables', 'describe_table', 'run_sql'], array_column($tools, 'name'));
        $this->assertTrue($tools[2]['annotations']['readOnlyHint']);

        $this->rpc('nope')->assertJsonPath('error.code', -32601);
    }

    public function test_tables_and_columns_without_the_blocked_ones(): void
    {
        $tables = array_column($this->tool('list_tables')['data']['tables'], null, 'name');
        $this->assertArrayHasKey('transfers', $tables);
        $this->assertStringContainsString('cID_Customer', $tables['transfers']['note']);
        $this->assertArrayNotHasKey('MyAthensTransfersAPP_users', $tables);
        $this->assertArrayNotHasKey('myat_activity_log', $tables);

        $columns = array_column($this->tool('describe_table', ['table' => 'transfers'])['data']['columns'], null, 'name');
        $this->assertTrue($columns['LeadPhone']['hidden']);
        $this->assertTrue($columns['Income']['generated']);
        $this->assertArrayNotHasKey('hidden', $columns['SalePrice']);

        $this->assertTrue($this->tool('describe_table', ['table' => 'MyAthensTransfersAPP_users'])['error']);
    }

    public function test_select_star_hides_names_phones_emails_and_files(): void
    {
        $answer = $this->tool('run_sql', ['sql' => 'SELECT * FROM transfers']);
        $this->assertFalse($answer['error']);
        $row = array_combine($answer['data']['columns'], $answer['data']['rows'][0]);

        $this->assertSame(SqlGuard::HIDDEN, $row['PassengerName']);
        $this->assertSame(SqlGuard::HIDDEN, $row['LeadName']);
        $this->assertSame(SqlGuard::HIDDEN, $row['LeadPhone']);
        $this->assertContains($row['LesseeName'], ['', null]); // empty stays empty, not «hidden»
        $this->assertSame('Call [phone] or mail [email] on arrival, flight A3 650', $row['Notes']);
        $this->assertSame('Athens Airport', $row['From']);
        $this->assertContains('LeadName', $answer['data']['hidden_columns']);
        $this->assertStringNotContainsString('Smith', json_encode($answer));
    }

    public function test_aggregates_and_row_limit(): void
    {
        $answer = $this->tool('run_sql', ['sql' => "SELECT TransferType, COUNT(*) AS jobs, SUM(SalePrice) AS sales FROM transfers WHERE Status <> '' GROUP BY TransferType;"]);
        $this->assertFalse($answer['error']);
        $this->assertSame([['Arrival', 1, '55.00']], array_map(fn ($r) => [$r[0], (int) $r[1], number_format((float) $r[2], 2, '.', '')], $answer['data']['rows']));

        $answer = $this->tool('run_sql', ['sql' => 'SELECT seq FROM seq_1_to_50', 'max_rows' => 10]);
        if (! $answer['error']) { // the sequence engine is MariaDB's
            $this->assertSame(10, $answer['data']['row_count']);
            $this->assertArrayHasKey('truncated', $answer['data']);
        }
    }

    public function test_only_safe_reads(): void
    {
        $refused = [
            'UPDATE transfers SET Pax = 9',
            'DELETE FROM transfers',
            'SELECT 1; DELETE FROM transfers',
            'SELECT LeadName FROM transfers',
            'SELECT CONCAT(`leadphone`) AS x FROM transfers',
            "SELECT TransferID FROM transfers WHERE LeadName LIKE 'J%'",
            'SELECT 1 AS a UNION SELECT * FROM transfers',
            'WITH t(a, b) AS (SELECT * FROM transfers) SELECT * FROM t',
            'SELECT * FROM (SELECT * FROM transfers) AS d(a, b)',
            'SELECT * FROM transfers /*! UNION SELECT 1 */',
            'SELECT * FROM transfers -- x',
            'SELECT * FROM transfers INTO OUTFILE \'/tmp/x\'',
            'SELECT * FROM transfers FOR UPDATE',
            'SELECT SLEEP(20)',
            'SELECT * FROM MyAthensTransfersAPP_users',
            'SELECT * FROM mysql.user',
            'SHOW TABLES',
        ];
        foreach ($refused as $sql) {
            $this->assertTrue($this->tool('run_sql', ['sql' => $sql])['error'], 'Should refuse: '.$sql);
        }
        $this->assertSame(3, (int) DB::table('transfers')->value('Pax'));
        $this->assertSame(1, DB::table('transfers')->count());

        // Hidden names inside quotes are only text; casts keep working.
        $ok = $this->tool('run_sql', ['sql' => "SELECT 'LeadName' AS label, CAST(SalePrice AS DECIMAL(10,2)) AS p, REPLACE(`From`, 'Athens ', '') AS f FROM transfers"]);
        $this->assertFalse($ok['error'], json_encode($ok));
        $this->assertSame('Airport', $ok['data']['rows'][0][2]);
    }

    public function test_the_database_refuses_writes_too(): void
    {
        // Even past the checks (e.g. a stored function that writes), the READ ONLY transaction stops it.
        $pdo = DatabaseTools::db()->getPdo();
        $pdo->exec('START TRANSACTION READ ONLY');
        try {
            $pdo->exec('UPDATE transfers SET Pax = 9');
            $this->fail('The write went through');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('READ ONLY', strtoupper($e->getMessage()));
        } finally {
            $pdo->exec('ROLLBACK');
            DB::purge('mcp');
        }
        $this->assertSame(3, (int) DB::table('transfers')->value('Pax'));
    }

    public function test_masking_rules(): void
    {
        $this->assertSame('[phone]', SqlGuard::mask('Notes', '+30 210 1234567'));
        $this->assertSame('Booking 12345', SqlGuard::mask('Notes', 'Booking 12345'));
        $this->assertSame('2026-11-04 10:00:00', SqlGuard::mask('TransferDate', '2026-11-04 10:00:00'));
        $this->assertSame('[binary 4 bytes]', SqlGuard::mask('x', "\xff\xfe\x00\x01"));
        $this->assertSame(SqlGuard::HIDDEN, SqlGuard::mask('email', 'a@b.gr'));
        $this->assertNull(SqlGuard::mask('LeadName', null));
    }
}
