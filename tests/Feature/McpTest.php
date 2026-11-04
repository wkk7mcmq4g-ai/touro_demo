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
        $this->assertSame(['list_tables', 'describe_table', 'run_sql', 'glossary', 'day_briefing', 'kpis', 'unassigned', 'to_invoice', 'fleet_usage', 'customer_report', 'booking_pace', 'data_checks'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
        }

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

    private function seedDay(): void
    {
        $this->emptyTables(['vehicles', 'vehicle_assignments', 'drivers', 'counterparties']);
        $van = DB::table('vehicles')->insertGetId(['VehicleName' => 'VITO 1', 'VehicleLicence' => 'IKE', 'Passengers' => 8], 'VehicleID');
        $driver = DB::table('drivers')->insertGetId(['Fullname' => 'Nikos Papas', 'Active' => 1], 'DriverID');
        DB::table('vehicle_assignments')->insert(['VehicleID' => $van, 'DriverID' => $driver, 'AssignmentDate' => Carbon::today()]);
        $viator = DB::table('counterparties')->insertGetId(['CounterShortName' => 'Viator', 'SupplierName' => 'Viator', 'IsSupplier' => 1], 'CID');
        DB::table('transfers')->update(['cID_Customer' => $viator]);
        $base = ['ImportDate' => Carbon::today(), 'TransferDate' => Carbon::today(), 'cID_Customer' => $viator, 'LeadName' => 'Secret Person'];
        DB::table('transfers')->insert($base + ['TransferTime' => '12:00', 'TransferType' => 'Tour', 'From' => 'Hotel', 'To' => 'Delphi', 'Status' => 'Completed', 'Pax' => 4,
            'SalePrice' => 400, 'PurchasePrice' => 0, 'CoachCompanyID' => 'VITO 1', 'Assistant' => 'TBA', 'TobeInvoiced' => 'Τιμολόγιο', 'InvoicedIssued' => '', 'PriceRcvd' => 100]);
        DB::table('transfers')->insert($base + ['TransferTime' => '18:00', 'TransferType' => 'Departure', 'From' => 'Hotel', 'To' => 'Airport', 'Status' => 'Cancelled', 'Pax' => 2, 'SalePrice' => 50]);
        DB::table('transfers')->insert(['TransferDate' => Carbon::today()->subYear()] + $base + ['TransferTime' => '09:00', 'TransferType' => 'Arrival', 'From' => 'Airport', 'To' => 'Hotel', 'Status' => 'Completed', 'Pax' => 2, 'SalePrice' => 100]);
    }

    public function test_day_briefing(): void
    {
        $this->seedDay();
        $answer = $this->tool('day_briefing');
        $this->assertFalse($answer['error'], json_encode($answer));
        $data = $answer['data'];

        $this->assertSame(Carbon::today()->toDateString(), $data['date']);
        $this->assertSame(['jobs' => 2, 'pax' => 7, 'sales' => 455, 'completed' => 1, 'cancelled' => 1], array_intersect_key($data['totals'], array_flip(['jobs', 'pax', 'sales', 'completed', 'cancelled'])));
        $this->assertCount(1, $data['attention']['no_vehicle']);
        $this->assertCount(1, $data['attention']['tours_without_guide']);
        $this->assertSame('Nikos Papas', $data['vehicles'][0]['driver']);
        $this->assertTrue($data['vehicles'][0]['own']);
        $this->assertStringEndsWith('/admin/transfers/'.$data['jobs'][0]['id'].'/edit', $data['jobs'][0]['link']);
        // Phones in notes and names never come out.
        $text = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Secret Person', $text);
        $this->assertStringNotContainsString('Smith', $text);
        $this->assertStringNotContainsString('6944', $text);
    }

    public function test_kpis_compare_and_breakdown(): void
    {
        $this->seedDay();
        $year = Carbon::today()->year;
        $answer = $this->tool('kpis', ['from' => Carbon::today()->toDateString(), 'to' => Carbon::today()->toDateString(), 'compare' => 'last_year', 'group_by' => 'customer']);
        $this->assertFalse($answer['error'], json_encode($answer));
        $data = $answer['data'];
        $this->assertSame(2, $data['totals']['jobs']);
        $this->assertEquals(455, $data['totals']['sales']);
        $this->assertEquals(400, $data['totals']['income']); // completed only: 400 − 0
        $this->assertEquals(300, $data['totals']['receivables']);
        $this->assertSame(1, $data['totals']['cancelled']);
        $this->assertEquals(100, $data['compared_with']['totals']['sales']);
        $this->assertEquals(355.0, $data['compared_with']['change_percent']['sales']);
        $this->assertSame('Viator', $data['by_customer'][0]['group']);

        $this->assertTrue($this->tool('kpis', ['from' => 'yesterday', 'to' => $year.'-12-31'])['error']);
    }

    public function test_unassigned_invoicing_fleet_and_customer(): void
    {
        $this->seedDay();
        $this->assertSame(1, $this->tool('unassigned')['data']['count']);

        $invoice = $this->tool('to_invoice')['data'];
        $this->assertSame(2, $invoice['documents_not_issued']['jobs']); // today's tour + last year's arrival
        $this->assertSame('Viator', $invoice['documents_not_issued']['per_customer'][0]['customer']);
        $this->assertEquals(400, $invoice['receivables']['total']);

        $fleet = $this->tool('fleet_usage')['data'];
        $this->assertSame('VITO 1', $fleet['own_vehicles'][0]['vehicle']);
        $this->assertSame(1, $fleet['without_vehicle']);

        $customer = $this->tool('customer_report', ['customer' => 'viat'])['data'];
        $this->assertSame('Viator', $customer['customer']['name']);
        $this->assertEquals(400, $customer['owed_by_customer']);
        $this->assertTrue($this->tool('customer_report', ['customer' => 'zzzz'])['error']);
    }

    public function test_prompts_glossary_and_links(): void
    {
        $prompts = $this->rpc('prompts/list')->assertOk()->json('result.prompts');
        $this->assertContains('enimerosi-imeras', array_column($prompts, 'name'));
        $this->assertContains('Ενημέρωση ημέρας', array_column($prompts, 'title'));

        $text = $this->rpc('prompts/get', ['name' => 'pelatis', 'arguments' => ['customer' => 'Viator']])->assertOk()->json('result.messages.0.content.text');
        $this->assertStringContainsString('«Viator»', $text);
        $this->assertStringContainsString('customer_report', $text);
        $this->rpc('prompts/get', ['name' => 'nope'])->assertJsonPath('error.code', -32602);

        $this->assertSame('business://glossary', $this->rpc('resources/list')->json('result.resources.0.uri'));
        $glossary = $this->rpc('resources/read', ['uri' => 'business://glossary'])->json('result.contents.0.text');
        $this->assertStringContainsString(config('business.name'), $glossary);
        $this->assertStringContainsString('CoachCompanyID', $this->tool('glossary')['data']['glossary']);

        $sql = $this->tool('run_sql', ['sql' => 'SELECT TransferID FROM transfers']);
        $id = (string) $sql['data']['rows'][0][0];
        $this->assertStringEndsWith('/admin/transfers/'.$id.'/edit', $sql['data']['transfer_links'][$id]);
    }

    public function test_booking_pace(): void
    {
        $this->emptyTables(['transfers', 'counterparties']);
        $cid = DB::table('counterparties')->insertGetId(['CounterShortName' => 'Viator', 'SupplierName' => 'Viator'], 'CID');
        $job = fn (Carbon $date, Carbon $booked, float $price, string $status = 'Pending') => DB::table('transfers')->insert([
            'ImportDate' => $booked, 'TransferDate' => $date, 'TransferTime' => '10:00', 'TransferType' => 'Arrival', 'From' => 'Airport', 'To' => 'Hotel',
            'Status' => $status, 'Pax' => 2, 'SalePrice' => $price, 'cID_Customer' => $cid]);
        $next = Carbon::today()->addMonthNoOverflow()->startOfMonth()->addDays(9);
        $job($next, Carbon::today()->subDays(40), 100);
        $job($next, Carbon::today()->subDays(2), 50);
        $job($next, Carbon::today(), 30, 'Cancelled');
        // Last year: one booked by this point, one later, one cancelled in the end.
        $job($next->copy()->subYear(), Carbon::today()->subYear()->subDays(5), 60, 'Completed');
        $job($next->copy()->subYear(), Carbon::today()->subYear()->addDays(20), 90, 'Completed');
        $job($next->copy()->subYear(), Carbon::today()->subYear()->subDays(30), 70, 'Cancelled');

        $data = $this->tool('booking_pace', ['months' => 2])['data'];
        $this->assertCount(2, $data['months']);
        $month = $data['months'][1];
        $this->assertSame($next->format('Y-m'), $month['month']);
        $this->assertSame(2, $month['booked_jobs']);
        $this->assertEquals(150, $month['booked_sales']);
        $this->assertSame(1, $month['last_year_same_point_jobs']);
        $this->assertEquals(60, $month['last_year_same_point_sales']);
        $this->assertEquals(150, $month['last_year_final_sales']);
        $this->assertEquals(150.0, $month['change_vs_same_point_percent']);
        $this->assertEquals(100.0, $month['share_of_last_year_final_percent']);
        $this->assertArrayHasKey('per_customer', $data['lead_time_last_12_months']);
    }

    public function test_data_checks(): void
    {
        $this->emptyTables(['transfers', 'counterparties', 'vehicles', 'vehicle_assignments']);
        $cid = DB::table('counterparties')->insertGetId(['CounterShortName' => 'Viator', 'SupplierName' => 'Viator'], 'CID');
        DB::table('vehicles')->insert(['VehicleName' => 'VITO 1', 'VehicleLicence' => 'IKE', 'Passengers' => 8]);
        $base = ['ImportDate' => Carbon::today()->subMonth(), 'TransferTime' => '10:00', 'TransferType' => 'Arrival', 'From' => 'Airport', 'To' => 'Hotel',
            'Status' => 'Pending', 'Pax' => '2', 'SalePrice' => 60, 'cID_Customer' => $cid, 'CarTypeID' => 'VAN'];
        $job = fn (array $a) => DB::table('transfers')->insertGetId(array_merge($base, $a), 'TransferID');
        // The usual price: 12 jobs at 60 in the last months.
        for ($i = 1; $i <= 12; $i++) {
            $job(['TransferDate' => Carbon::today()->subDays(40 + $i), 'Status' => 'Completed', 'SupplierCode' => 'R'.$i]);
        }
        $noPrice = $job(['TransferDate' => Carbon::yesterday(), 'Status' => 'Completed', 'SalePrice' => 0]);
        $comingNoPrice = $job(['TransferDate' => Carbon::today()->addDays(3), 'SalePrice' => null]);
        $tbd = $job(['TransferDate' => Carbon::tomorrow(), 'TransferTime' => 'TBD - ']);
        $noPax = $job(['TransferDate' => Carbon::today()->addDays(5), 'Pax' => '']);
        $dupe1 = $job(['TransferDate' => Carbon::today()->addDays(4), 'SupplierCode' => 'X1']);
        $dupe2 = $job(['TransferDate' => Carbon::today()->addDays(4), 'SupplierCode' => 'X1']);
        $job(['TransferDate' => Carbon::today()->addDays(4), 'SupplierCode' => 'X1', 'TransferTime' => '18:00']); // same booking, other time: fine
        $over = $job(['TransferDate' => Carbon::today()->addDays(2), 'Pax' => '11', 'CoachCompanyID' => 'VITO 1']);
        $noDriver = $job(['TransferDate' => Carbon::today(), 'CoachCompanyID' => 'VITO 1']);
        $cheap = $job(['TransferDate' => Carbon::today()->addDays(6), 'SalePrice' => 20]);

        $answer = $this->tool('data_checks');
        $this->assertFalse($answer['error'], json_encode($answer));
        $checks = $answer['data']['checks'];
        $ids = fn (string $key) => array_column($checks[$key]['jobs'], 'id');

        $this->assertSame([$noPrice], $ids('completed_without_price'));
        $this->assertSame([$comingNoPrice], $ids('coming_without_price'));
        $this->assertSame([$tbd], $ids('no_time'));
        $this->assertSame([$noPax], $ids('no_passengers'));
        $this->assertEqualsCanonicalizing([$dupe1, $dupe2], $ids('possible_duplicates'));
        $this->assertSame([$over], $ids('over_seats'));
        $this->assertSame(8, $checks['over_seats']['jobs'][0]['seats']);
        $this->assertSame([$noDriver], $ids('own_vehicle_without_driver'));
        $this->assertSame([$cheap], $ids('price_far_below_usual'));
        $this->assertEqualsWithDelta(60, $checks['price_far_below_usual']['jobs'][0]['usual_price'], 5); // its own price is in the average too
        $this->assertStringEndsWith('/admin/transfers/'.$cheap.'/edit', $checks['price_far_below_usual']['jobs'][0]['link']);
    }
}
