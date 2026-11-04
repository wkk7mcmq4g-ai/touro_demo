<?php

namespace App\Mcp;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Ready-made reports for the assistant, so common questions get the same numbers as the app's
 * screens without writing SQL: day_briefing, kpis, unassigned, to_invoice, fleet_usage,
 * customer_report. Same rules as the app: cancelled jobs left out, "no vehicle" = empty Coach,
 * own vehicle = Coach is a vehicles.VehicleName, Income/Assets as the database calculates them
 * (Completed only). Fixed queries over the MCP connection (DatabaseTools::db); no personal data.
 * Every job carries a link to it in the app.
 */
class ReportTools
{
    private const PAX = "CAST(IF(t.`Pax` REGEXP '^[0-9]+$', t.`Pax`, '0') AS UNSIGNED)";

    /**
     * The day's driver of the job's vehicle, else the partner coach company's name: the same as the
     * database function Get_Driver_name, written out because a SELECT-only MySQL user (MCP_DB_USERNAME)
     * may not EXECUTE routines.
     */
    private const DRIVER = "IFNULL(IFNULL((SELECT d.Fullname FROM vehicle_assignments va JOIN vehicles vd ON va.VehicleID = vd.VehicleID JOIN drivers d ON d.DriverID = va.DriverID WHERE va.AssignmentDate = t.TransferDate AND vd.VehicleName = t.CoachCompanyID LIMIT 1), (SELECT cc.CounterShortName FROM counterparties cc WHERE cc.CoachName = t.CoachCompanyID AND IFNULL(cc.CoachName, '') <> '' LIMIT 1)), '')";

    private const MAX_JOBS = 300;

    /** @return list<array> */
    public static function definitions(): array
    {
        $readOnly = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $date = fn (string $what): array => ['type' => 'string', 'format' => 'date', 'description' => $what.' (YYYY-MM-DD)'];

        return [
            [
                'name' => 'day_briefing',
                'title' => 'Day briefing',
                'description' => 'Everything about one day of operations: totals (jobs, passengers, by type, sales), jobs without a vehicle, Pending jobs, tours without a guide, jobs with open issues, how busy each vehicle/coach is, and the full job list (time, type, route, pax, customer, vehicle, driver, status, link). Default: today.',
                'inputSchema' => ['type' => 'object', 'properties' => ['date' => $date('The day; default today')]],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'kpis',
                'title' => 'Key figures for a period',
                'description' => 'Jobs, passengers, sales, purchase cost, expenses, income (profit, completed jobs only), receivables and cancellations for a period, optionally compared with the previous period or the same period last year, and broken down by month, week, day, transfer type, customer, or coach. Cancelled jobs are left out of everything except the cancellations count.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'from' => $date('First day'),
                        'to' => $date('Last day'),
                        'compare' => ['type' => 'string', 'enum' => ['none', 'previous', 'last_year'], 'description' => 'Compare with the period just before or the same dates last year (default last_year)'],
                        'group_by' => ['type' => 'string', 'enum' => ['none', 'month', 'week', 'day', 'type', 'customer', 'coach'], 'description' => 'Breakdown (default none)'],
                    ],
                    'required' => ['from', 'to'],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'unassigned',
                'title' => 'Jobs without a vehicle',
                'description' => 'Upcoming jobs with no vehicle/coach yet (not cancelled), in time order, with route, pax, customer and link. Default: today to 7 days ahead.',
                'inputSchema' => ['type' => 'object', 'properties' => ['from' => $date('First day; default today'), 'to' => $date('Last day; default today + 7')]],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'to_invoice',
                'title' => 'Invoicing and money owed',
                'description' => 'Completed jobs whose document (receipt/invoice) is not issued yet, per customer with the jobs; and money still owed by customers (receivables = sale price minus received, completed jobs) and owed to partners (payables), per customer/coach. Optional period on the transfer date.',
                'inputSchema' => ['type' => 'object', 'properties' => ['from' => $date('First day (optional)'), 'to' => $date('Last day (optional)')]],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'fleet_usage',
                'title' => 'Fleet usage',
                'description' => 'Per own vehicle: jobs, passengers, sales, days used, utilisation and drivers; per outside coach (partner): jobs, passengers and purchase cost. Default: the last 30 days.',
                'inputSchema' => ['type' => 'object', 'properties' => ['from' => $date('First day; default 30 days ago'), 'to' => $date('Last day; default today')]],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'customer_report',
                'title' => 'One customer',
                'description' => 'One customer (agency/platform, found by part of its name): jobs, sales and income per month, transfer types, cancellation rate, money owed, documents to issue, upcoming jobs. Default period: this year and last year.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['customer' => ['type' => 'string', 'description' => 'Part of the customer name, e.g. Viator'], 'from' => $date('First day (optional)'), 'to' => $date('Last day (optional)')],
                    'required' => ['customer'],
                ],
                'annotations' => $readOnly,
            ],
        ];
    }

    public static function has(string $name): bool
    {
        return in_array($name, array_column(self::definitions(), 'name'), true);
    }

    /** @return array{ok: bool, data?: array, error?: string} */
    public static function call(string $name, array $args): array
    {
        try {
            $data = match ($name) {
                'day_briefing' => self::dayBriefing(self::date($args['date'] ?? null, Carbon::today())),
                'kpis' => self::kpis(self::date($args['from'] ?? null), self::date($args['to'] ?? null), (string) ($args['compare'] ?? 'last_year'), (string) ($args['group_by'] ?? 'none')),
                'unassigned' => self::unassigned(self::date($args['from'] ?? null, Carbon::today()), self::date($args['to'] ?? null, Carbon::today()->addDays(7))),
                'to_invoice' => self::toInvoice(self::date($args['from'] ?? null, Carbon::create(2000)), self::date($args['to'] ?? null, Carbon::create(2100))),
                'fleet_usage' => self::fleetUsage(self::date($args['from'] ?? null, Carbon::today()->subDays(30)), self::date($args['to'] ?? null, Carbon::today())),
                'customer_report' => self::customerReport((string) ($args['customer'] ?? ''), self::date($args['from'] ?? null, Carbon::today()->subYear()->startOfYear()), self::date($args['to'] ?? null, Carbon::today()->endOfYear())),
            };
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (QueryException $e) {
            report($e);
            $message = (string) preg_replace('/\s*\(Connection: .*$/s', '', $e->getMessage());

            return ['ok' => false, 'error' => 'The database refused the report: '.$message.' Use run_sql instead.'];
        }

        return isset($data['error']) ? ['ok' => false, 'error' => $data['error']] : ['ok' => true, 'data' => $data];
    }

    public static function dayBriefing(Carbon $day): array
    {
        $d = $day->toDateString();
        $jobs = self::jobs(self::active()->where('t.TransferDate', $d));
        $live = $jobs;
        $count = fn (callable $f): array => array_values(array_filter($live, $f));

        $byType = [];
        $byVehicle = [];
        foreach ($live as $j) {
            $byType[$j['type']] = ($byType[$j['type']] ?? 0) + 1;
            if ($j['vehicle'] !== '') {
                $key = $j['vehicle'];
                $byVehicle[$key] ??= ['vehicle' => $key, 'own' => $j['own_vehicle'], 'driver' => $j['driver'], 'jobs' => 0, 'pax' => 0, 'first' => $j['time'], 'last' => $j['time']];
                $byVehicle[$key]['jobs']++;
                $byVehicle[$key]['pax'] += $j['pax'];
                $byVehicle[$key]['last'] = $j['time'];
            }
        }
        arsort($byType);
        usort($byVehicle, fn ($a, $b) => $b['jobs'] <=> $a['jobs']);

        $cancelled = (int) self::db()->table('transfers as t')->where('t.TransferDate', $d)->where('t.Status', 'Cancelled')->count();

        return [
            'date' => $d,
            'weekday' => $day->locale('el')->dayName,
            'totals' => [
                'jobs' => count($live),
                'pax' => array_sum(array_column($live, 'pax')),
                'sales' => round(array_sum(array_column($live, 'sale_price')), 2),
                'completed' => count($count(fn ($j) => $j['status'] === 'Completed')),
                'cancelled' => $cancelled,
                'by_type' => $byType,
            ],
            'attention' => [
                'no_vehicle' => $count(fn ($j) => $j['vehicle'] === ''),
                'pending' => array_column($count(fn ($j) => $j['status'] === 'Pending'), 'id'),
                'tours_without_guide' => array_column($count(fn ($j) => str_starts_with($j['type'], 'Tour') && in_array($j['guide'], ['', 'TBA'], true)), 'id'),
                'open_issues' => array_column($count(fn ($j) => $j['issues'] !== []), 'issues', 'id'),
            ],
            'vehicles' => $byVehicle,
            'jobs' => $jobs,
            'app_link' => self::url('/admin/today?date='.$d),
        ];
    }

    public static function kpis(Carbon $from, Carbon $to, string $compare, string $groupBy): array
    {
        if ($to->lt($from)) {
            throw new \InvalidArgumentException('"to" is before "from".');
        }
        $out = ['period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'totals' => self::figures($from, $to)];

        if ($compare !== 'none') {
            [$cFrom, $cTo] = $compare === 'previous'
                ? [$from->copy()->subDays($from->diffInDays($to) + 1), $from->copy()->subDay()]
                : [$from->copy()->subYearNoOverflow(), $to->copy()->subYearNoOverflow()];
            $other = self::figures($cFrom, $cTo);
            $change = [];
            foreach ($out['totals'] as $k => $v) {
                if (is_numeric($v) && is_numeric($other[$k] ?? null)) {
                    $change[$k] = $other[$k] == 0 ? null : round(($v - $other[$k]) / abs($other[$k]) * 100, 1);
                }
            }
            $out['compared_with'] = ['label' => $compare, 'from' => $cFrom->toDateString(), 'to' => $cTo->toDateString(), 'totals' => $other, 'change_percent' => $change];
        }

        $group = [
            'month' => "DATE_FORMAT(t.TransferDate, '%Y-%m')",
            'week' => "DATE_FORMAT(t.TransferDate, '%x-W%v')",
            'day' => 'DATE(t.TransferDate)',
            'type' => 't.TransferType',
            'customer' => "IFNULL(c.CounterShortName, '(none)')",
            'coach' => "IF(IFNULL(t.CoachCompanyID, '') = '', '(no vehicle)', t.CoachCompanyID)",
        ][$groupBy] ?? null;
        if ($group) {
            $rows = self::active()
                ->leftJoin('counterparties as c', 'c.CID', '=', 't.cID_Customer')
                ->whereBetween('t.TransferDate', [$from->toDateString(), $to->toDateString()])
                ->selectRaw($group.' AS `group`, COUNT(*) AS jobs, SUM('.self::PAX.') AS pax, ROUND(SUM(IFNULL(t.SalePrice, 0)), 2) AS sales, ROUND(SUM(IFNULL(t.PurchasePrice, 0)), 2) AS purchase, ROUND(SUM(IFNULL(t.Income, 0)), 2) AS income')
                ->groupByRaw($group)
                ->orderByRaw(in_array($groupBy, ['customer', 'coach', 'type'], true) ? 'sales DESC' : '`group`')
                ->limit(200)->get();
            $out['by_'.$groupBy] = array_map(fn ($r) => self::numbers((array) $r), $rows->all());
        }

        return $out;
    }

    public static function unassigned(Carbon $from, Carbon $to): array
    {
        $jobs = self::jobs(self::active()->whereBetween('t.TransferDate', [$from->toDateString(), $to->toDateString()])->whereRaw("IFNULL(t.CoachCompanyID, '') = ''"));
        $perDay = [];
        foreach ($jobs as $j) {
            $perDay[$j['date']] = ($perDay[$j['date']] ?? 0) + 1;
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'count' => count($jobs), 'per_day' => $perDay, 'jobs' => $jobs];
    }

    public static function toInvoice(Carbon $from, Carbon $to): array
    {
        $period = fn (Builder $q): Builder => $q->whereBetween('t.TransferDate', [$from->toDateString(), $to->toDateString()]);
        $notIssued = $period(self::db()->table('transfers as t'))->where('t.Status', 'Completed')
            ->whereRaw("IFNULL(t.TobeInvoiced, '') <> 'Όχι'")->whereRaw("IFNULL(t.InvoicedIssued, '') <> 'Ναι'");

        $perCustomer = (clone $notIssued)->leftJoin('counterparties as c', 'c.CID', '=', 't.cID_Customer')
            ->selectRaw("IFNULL(c.CounterShortName, '(none)') AS customer, IFNULL(t.TobeInvoiced, '') AS document, COUNT(*) AS jobs, ROUND(SUM(IFNULL(t.SalePrice, 0)), 2) AS amount, MIN(t.TransferDate) AS oldest")
            ->groupBy('customer', 'document')->orderByDesc('amount')->limit(100)->get();

        $owed = $period(self::db()->table('transfers as t'))->where('t.Status', 'Completed')->where('t.Assets', '>', 0)
            ->leftJoin('counterparties as c', 'c.CID', '=', 't.cID_Customer')
            ->selectRaw("IFNULL(c.CounterShortName, '(none)') AS customer, COUNT(*) AS jobs, ROUND(SUM(t.Assets), 2) AS owed, MIN(t.TransferDate) AS oldest")
            ->groupBy('customer')->orderByDesc('owed')->limit(50)->get();

        $payable = $period(self::db()->table('transfers as t'))->where('t.Status', 'Completed')->where('t.Liabilities', '>', 0)
            ->selectRaw("IF(IFNULL(t.CoachCompanyID, '') = '', '(none)', t.CoachCompanyID) AS coach, COUNT(*) AS jobs, ROUND(SUM(t.Liabilities), 2) AS to_pay, MIN(t.TransferDate) AS oldest")
            ->groupBy('coach')->orderByDesc('to_pay')->limit(50)->get();

        return [
            'documents_not_issued' => [
                'jobs' => (int) (clone $notIssued)->count(),
                'amount' => round((float) (clone $notIssued)->sum('t.SalePrice'), 2),
                'per_customer' => array_map(fn ($r) => self::numbers((array) $r), $perCustomer->all()),
                'jobs_list' => self::jobs((clone $notIssued)->leftJoin('counterparties as c', 'c.CID', '=', 't.cID_Customer'), 100, true),
                'app_link' => self::url('/admin/transfers'),
                'in_the_app' => 'Transfers → Προβολές → «Ολοκληρωμένα · Χωρίς παραστατικό»',
            ],
            'receivables' => ['total' => round(array_sum(array_column($owed->all(), 'owed')), 2), 'per_customer' => array_map(fn ($r) => self::numbers((array) $r), $owed->all())],
            'payables' => ['total' => round(array_sum(array_column($payable->all(), 'to_pay')), 2), 'per_coach' => array_map(fn ($r) => self::numbers((array) $r), $payable->all())],
        ];
    }

    public static function fleetUsage(Carbon $from, Carbon $to): array
    {
        $days = $from->diffInDays($to) + 1;
        $base = fn () => self::active()->whereBetween('t.TransferDate', [$from->toDateString(), $to->toDateString()]);

        $own = $base()->join('vehicles as v', 'v.VehicleName', '=', 't.CoachCompanyID')
            ->selectRaw('v.VehicleName AS vehicle, v.Passengers AS seats, COUNT(*) AS jobs, SUM('.self::PAX.') AS pax, ROUND(SUM(IFNULL(t.SalePrice, 0)), 2) AS sales, COUNT(DISTINCT t.TransferDate) AS days_used, GROUP_CONCAT(DISTINCT '.self::DRIVER." SEPARATOR ', ') AS drivers")
            ->groupBy('v.VehicleName', 'v.Passengers')->orderByDesc('jobs')->get();

        $partners = $base()->whereRaw("IFNULL(t.CoachCompanyID, '') <> ''")
            ->whereNotExists(fn (Builder $q) => $q->from('vehicles as v')->whereColumn('v.VehicleName', 't.CoachCompanyID'))
            ->selectRaw('t.CoachCompanyID AS coach, COUNT(*) AS jobs, SUM('.self::PAX.') AS pax, ROUND(SUM(IFNULL(t.SalePrice, 0)), 2) AS sales, ROUND(SUM(IFNULL(t.PurchasePrice, 0)), 2) AS purchase_cost')
            ->groupBy('t.CoachCompanyID')->orderByDesc('jobs')->limit(50)->get();

        $own = array_map(function ($r) use ($days) {
            $r = self::numbers((array) $r);
            $r['utilisation_percent'] = round($r['days_used'] / $days * 100, 1);

            return $r;
        }, $own->all());

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days],
            'own_vehicles' => $own,
            'partners' => array_map(fn ($r) => self::numbers((array) $r), $partners->all()),
            'without_vehicle' => (int) $base()->whereRaw("IFNULL(t.CoachCompanyID, '') = ''")->count(),
        ];
    }

    public static function customerReport(string $name, Carbon $from, Carbon $to): array
    {
        $name = trim($name);
        if (mb_strlen($name) < 2) {
            return ['error' => 'Give at least 2 letters of the customer name.'];
        }
        $matches = self::db()->table('counterparties')
            ->where(fn (Builder $q) => $q->where('CounterShortName', 'like', '%'.$name.'%')->orWhere('SupplierName', 'like', '%'.$name.'%'))
            ->select('CID', 'CounterShortName')->limit(10)->get();
        if ($matches->isEmpty()) {
            return ['error' => 'No customer matches "'.$name.'".'];
        }
        $exact = $matches->first(fn ($c) => strcasecmp((string) $c->CounterShortName, $name) === 0);
        if (! $exact && $matches->count() > 1) {
            $jobs = self::db()->table('transfers')->whereIn('cID_Customer', $matches->pluck('CID'))->selectRaw('cID_Customer, COUNT(*) n')->groupBy('cID_Customer')->pluck('n', 'cID_Customer');
            $matches = $matches->sortByDesc(fn ($c) => $jobs[$c->CID] ?? 0)->values();
        }
        $customer = $exact ?: $matches->first();
        $cid = $customer->CID;
        $range = [$from->toDateString(), $to->toDateString()];
        $all = fn () => self::db()->table('transfers as t')->where('t.cID_Customer', $cid);

        $monthly = self::active()->where('t.cID_Customer', $cid)->whereBetween('t.TransferDate', $range)
            ->selectRaw("DATE_FORMAT(t.TransferDate, '%Y-%m') AS month, COUNT(*) AS jobs, SUM(".self::PAX.') AS pax, ROUND(SUM(IFNULL(t.SalePrice, 0)), 2) AS sales, ROUND(SUM(IFNULL(t.Income, 0)), 2) AS income')
            ->groupBy('month')->orderBy('month')->get();
        $types = self::active()->where('t.cID_Customer', $cid)->whereBetween('t.TransferDate', $range)
            ->selectRaw('t.TransferType AS type, COUNT(*) AS jobs, ROUND(SUM(IFNULL(t.SalePrice, 0)), 2) AS sales')
            ->groupBy('t.TransferType')->orderByDesc('jobs')->get();
        $total = (int) $all()->whereBetween('t.TransferDate', $range)->count();
        $cancelled = (int) $all()->whereBetween('t.TransferDate', $range)->where('t.Status', 'Cancelled')->count();

        return [
            'customer' => ['id' => $cid, 'name' => $customer->CounterShortName, 'other_matches' => $matches->where('CID', '!=', $cid)->pluck('CounterShortName')->values()->all()],
            'period' => ['from' => $range[0], 'to' => $range[1]],
            'monthly' => array_map(fn ($r) => self::numbers((array) $r), $monthly->all()),
            'by_type' => array_map(fn ($r) => self::numbers((array) $r), $types->all()),
            'cancellation_rate_percent' => $total ? round($cancelled / $total * 100, 1) : 0,
            'owed_by_customer' => round((float) $all()->where('t.Status', 'Completed')->sum('t.Assets'), 2),
            'documents_not_issued' => [
                'jobs' => (int) $all()->where('t.Status', 'Completed')->whereRaw("IFNULL(t.TobeInvoiced, '') <> 'Όχι'")->whereRaw("IFNULL(t.InvoicedIssued, '') <> 'Ναι'")->count(),
                'amount' => round((float) $all()->where('t.Status', 'Completed')->whereRaw("IFNULL(t.TobeInvoiced, '') <> 'Όχι'")->whereRaw("IFNULL(t.InvoicedIssued, '') <> 'Ναι'")->sum('t.SalePrice'), 2),
            ],
            'upcoming' => self::jobs(self::active()->where('t.cID_Customer', $cid)->where('t.TransferDate', '>=', Carbon::today()->toDateString()), 30),
            'app_link' => self::url('/admin/counterparties/'.$cid.'/edit'),
        ];
    }

    /* ---------------------------------------------------------------- helpers */

    /** Sales, costs and counts for a period (cancelled out, except their own count). */
    private static function figures(Carbon $from, Carbon $to): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $r = (array) self::active()->whereBetween('t.TransferDate', $range)->selectRaw(
            'COUNT(*) AS jobs, IFNULL(SUM('.self::PAX.'), 0) AS pax, '
            .'ROUND(IFNULL(SUM(t.SalePrice), 0), 2) AS sales, ROUND(IFNULL(SUM(t.PurchasePrice), 0), 2) AS purchase_cost, '
            .'ROUND(IFNULL(SUM(t.Expense), 0), 2) AS expenses, ROUND(IFNULL(SUM(t.ExtraIncome), 0), 2) AS extra_income, '
            .'ROUND(IFNULL(SUM(t.Income), 0), 2) AS income, ROUND(IFNULL(SUM(t.Assets), 0), 2) AS receivables, '
            ."IFNULL(SUM(t.Status = 'Completed'), 0) AS completed, IFNULL(SUM(t.Status = 'Pending'), 0) AS pending, "
            ."IFNULL(SUM(IFNULL(t.CoachCompanyID, '') = ''), 0) AS without_vehicle"
        )->first();
        $r = self::numbers($r);
        $r['average_sale'] = $r['jobs'] ? round($r['sales'] / $r['jobs'], 2) : 0;
        $r['cancelled'] = (int) self::db()->table('transfers as t')->whereBetween('t.TransferDate', $range)->where('t.Status', 'Cancelled')->count();

        return $r;
    }

    /**
     * Jobs as the assistant sees them (no personal data), in time order.
     *
     * @return list<array>
     */
    private static function jobs(Builder $query, int $limit = self::MAX_JOBS, bool $joined = false): array
    {
        if (! $joined) {
            $query->leftJoin('counterparties as c', 'c.CID', '=', 't.cID_Customer');
        }
        $rows = $query
            ->leftJoin('vehicles as v', 'v.VehicleName', '=', 't.CoachCompanyID')
            ->orderBy('t.TransferDate')->orderByRaw('t.TransferTime_sort IS NULL, t.TransferTime_sort')->orderBy('t.TransferID')
            ->limit($limit)
            ->selectRaw('t.TransferID, t.TransferDate, t.TransferTime, t.TransferType, t.`From`, t.`To`, t.Flight_Ship_Num_From, '.self::PAX.' AS pax, '
                .'c.CounterShortName AS customer, t.CoachCompanyID, v.VehicleID AS own, '.self::DRIVER.' AS driver, t.Status, t.Assistant, '
                .'t.SalePrice, t.OperationalIssuesFlag, t.FinancialIssuesFlag, t.OpenChargesFlag, t.DriverNotes')
            ->get();

        return array_map(fn (object $r): array => [
            'id' => (int) $r->TransferID,
            'date' => substr((string) $r->TransferDate, 0, 10),
            'time' => (string) $r->TransferTime,
            'type' => (string) $r->TransferType,
            'from' => SqlGuard::scrub((string) $r->From),
            'to' => SqlGuard::scrub((string) $r->To),
            'flight_ship' => (string) $r->Flight_Ship_Num_From,
            'pax' => (int) $r->pax,
            'customer' => (string) $r->customer,
            'vehicle' => (string) $r->CoachCompanyID,
            'own_vehicle' => $r->own !== null,
            'driver' => (string) $r->driver,
            'status' => (string) $r->Status,
            'guide' => SqlGuard::scrub((string) $r->Assistant),
            'sale_price' => (float) $r->SalePrice,
            'issues' => array_keys(array_filter(['operational' => $r->OperationalIssuesFlag === 'Yes', 'financial' => $r->FinancialIssuesFlag === 'Yes', 'open_charges' => $r->OpenChargesFlag === 'Yes'])),
            'driver_notes' => mb_substr(SqlGuard::scrub((string) $r->DriverNotes), 0, 200),
            'link' => self::transferUrl((int) $r->TransferID),
        ], $rows->all());
    }

    private static function active(): Builder
    {
        return self::db()->table('transfers as t')->where(fn (Builder $q) => $q->where('t.Status', '<>', 'Cancelled')->orWhereNull('t.Status'));
    }

    private static function db(): Connection
    {
        return DatabaseTools::db();
    }

    private static function date(mixed $value, ?Carbon $default = null): Carbon
    {
        if ($value === null || $value === '') {
            if ($default) {
                return $default->copy()->startOfDay();
            }
            throw new \InvalidArgumentException('A date is missing (YYYY-MM-DD).');
        }
        try {
            return Carbon::createFromFormat('!Y-m-d', (string) $value);
        } catch (Throwable) {
            throw new \InvalidArgumentException('Not a date: "'.$value.'" (use YYYY-MM-DD).');
        }
    }

    /** Numeric strings from the database as numbers. */
    private static function numbers(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_string($v) && is_numeric($v) && ! in_array($k, ['group', 'month', 'oldest', 'customer', 'coach', 'vehicle', 'document', 'type'], true)) {
                $row[$k] = str_contains($v, '.') ? (float) $v : (int) $v;
            }
        }

        return $row;
    }

    public static function transferUrl(int $id): string
    {
        return self::url('/admin/transfers/'.$id.'/edit');
    }

    private static function url(string $path): string
    {
        // The address the assistant called (the live site), or APP_URL outside a request.
        return url($path);
    }
}
