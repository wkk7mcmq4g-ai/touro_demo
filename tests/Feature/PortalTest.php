<?php

namespace Tests\Feature;

use App\Filament\Portal\Pages\HotelCharges;
use App\Filament\Portal\Pages\MyAssignments;
use App\Filament\Portal\Resources\BookingRequests\Pages\CreateBookingRequest;
use App\Filament\Portal\Resources\BookingRequests\Pages\ListBookingRequests;
use App\Filament\Portal\Resources\MyFuel\Pages\CreateMyFuel;
use App\Filament\Portal\Resources\MyFuel\Pages\ListMyFuel;
use App\Filament\Portal\Resources\MyJobs\MyJobResource;
use App\Filament\Portal\Resources\MyJobs\Pages\ListMyJobs;
use App\Filament\Portal\Resources\MyTransfers\MyTransferResource;
use App\Filament\Portal\Resources\MyTransfers\Pages\EditMyTransfer;
use App\Filament\Portal\Resources\MyTransfers\Pages\ListMyTransfers;
use App\Models\DailyRecipient;
use App\Models\Transfer;
use App\Models\TransfersLoad;
use App\Models\User;
use App\Models\VTransfer;
use App\Support\Portal;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** The portal for partners, suppliers and hotels: each sees only their own data. */
class PortalTest extends TestCase
{
    private int $ours;

    private int $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyTables(['transfers', 'transfers_load', 'counterparties', 'transfer_charges', 'optionvalues', 'status_values', 'myat_transfers_files', 'myat_transfers_load_files']);
        Portal::flush();
        $this->ours = DB::table('counterparties')->insertGetId(['CounterShortName' => 'LS', 'SupplierName' => 'LS Tours', 'IsSupplier' => 1, 'LesseName' => 'LS'], 'CID');
        $this->theirs = DB::table('counterparties')->insertGetId(['CounterShortName' => 'OTHER', 'SupplierName' => 'Other', 'IsSupplier' => 1, 'LesseName' => 'O'], 'CID');
        DB::table('optionvalues')->insert([['Option' => 'TransferType', 'Value' => 'Arrival'], ['Option' => 'CarType', 'Value' => 'VAN']]);
        DB::table('status_values')->insert([['Status_Group' => 'Partner', 'StatusValue' => 'Pending'], ['Status_Group' => 'Partner', 'StatusValue' => 'Cancelled']]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
    }

    private function partner(): void
    {
        $user = $this->makeLegacyUser('Partner');
        DB::table('counterparties')->where('CID', $this->ours)->update(['UserID' => $user->ID]);
        $this->actingAs($user);
    }

    private function transfer(int $customer, array $attributes = []): Transfer
    {
        $id = DB::table('transfers')->insertGetId(array_merge([
            'ImportDate' => Carbon::today(), 'cID_Customer' => $customer, 'TransferType' => 'Arrival', 'TransferDate' => Carbon::today()->addDays(3),
            'TransferTime' => '10:00', 'From' => 'Airport', 'To' => 'Hotel', 'CarTypeID' => 'VAN', 'Status' => 'Pending', 'LesseeName' => 'x', 'Pax' => '2',
        ], $attributes), 'TransferID');

        return Transfer::findOrFail($id);
    }

    public function test_office_and_portal_logins_are_kept_apart(): void
    {
        $this->actingAs($this->makeLegacyUser('Partner'));
        $this->get('/portal/transfers')->assertOk();
        // The back office is not theirs: they are sent to their own panel.
        $this->get('/admin/transfers')->assertRedirect(url('/portal'));
    }

    public function test_office_users_cannot_use_the_portal(): void
    {
        $this->actingAs($this->makeLegacyUser('Admin'));
        $this->get('/portal/transfers')->assertRedirect(url('/admin'));
    }

    /** A job for the driver of $user today, through the vehicle assigned to them (as v_transfers works). */
    private function driverJob(User $user, string $lead): int
    {
        $vehicle = DB::table('vehicles')->insertGetId(['VehicleName' => 'VITO '.$lead, 'VehicleLicence' => 'IKE'], 'VehicleID');
        $driver = DB::table('drivers')->insertGetId(['Fullname' => 'Driver '.$lead, 'UserID' => $user->ID, 'Active' => 1], 'DriverID');
        DB::table('vehicle_assignments')->insert(['VehicleID' => $vehicle, 'DriverID' => $driver, 'AssignmentDate' => Carbon::today()]);

        return $this->transfer($this->ours, ['CoachCompanyID' => 'VITO '.$lead, 'TransferDate' => Carbon::today(), 'LeadName' => $lead])->TransferID;
    }

    public function test_drivers_see_their_own_jobs_vouchers_and_files(): void
    {
        $this->emptyTables(['vehicles', 'drivers', 'vehicle_assignments']);
        $me = $this->makeLegacyUser('Drivers');
        $other = $this->makeLegacyUser('Drivers');
        $mine = $this->driverJob($me, 'Mine');
        $theirs = $this->driverJob($other, 'Theirs');
        $this->actingAs($me);

        Livewire::test(ListMyJobs::class)->assertSee('Mine')->assertDontSee('Theirs');
        $this->get(route('vouchers.show', ['Voucher', $mine]))->assertOk();
        // The card's Voucher is the PDF itself, as PHPRunner, saved through pdf-download.js on Android.
        $this->actingAs($me);
        Livewire::test(ListMyJobs::class)->assertSeeHtml('data-myat-pdf="Voucher-'.$mine.'.pdf"')->assertDontSeeHtml('download="Voucher-')
            ->assertSeeHtml('href="'.route('vouchers.show', ['Voucher', $mine]).'"');
        $this->get(route('vouchers.show', ['Voucher', $theirs]))->assertNotFound();
        // The portal opens it as a page (some Android phones cannot open the downloaded PDF), with a link to the PDF.
        $this->get(route('vouchers.show', ['Voucher', $mine, 'view' => 'page']))->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertSee('name="viewport"', false)
            ->assertSee('href="'.route('vouchers.show', ['Voucher', $mine]).'" data-myat-pdf="Voucher-'.$mine.'.pdf"', false);
        $this->get(route('vouchers.show', ['Voucher', $theirs, 'view' => 'page']))->assertNotFound();

        $file = DB::table('myat_transfers_files')->insertGetId(['TransferID' => $theirs, 'Flnm' => 'x.pdf', 'Attachment' => '%PDF x']);
        $this->get(route('transfer-files.download', $file))->assertNotFound();
        $this->get('/portal/transfers')->assertForbidden();
    }

    public function test_drivers_record_the_payment_they_collect_on_cash_jobs_as_phprunner(): void
    {
        $this->emptyTables(['vehicles', 'drivers', 'vehicle_assignments']);
        $me = $this->makeLegacyUser('Drivers');
        $cash = $this->driverJob($me, 'Mine');
        DB::table('transfers')->where('TransferID', $cash)->update(['PaymentType' => 'Cash']);
        $prepaid = $this->transfer($this->ours, ['CoachCompanyID' => 'VITO Mine', 'TransferDate' => Carbon::today(), 'PaymentType' => 'Viator'])->TransferID;
        $this->actingAs($me);

        Livewire::test(ListMyJobs::class)
            ->assertSee('Πληρωμή στον οδηγό')
            ->assertActionVisible(TestAction::make('collect')->table($cash))
            ->assertActionHidden(TestAction::make('collect')->table($prepaid))
            ->callAction(TestAction::make('collect')->table($cash), data: ['type' => 'Card'])
            ->assertHasNoFormErrors()
            ->assertSee('Εισπράχθηκε · Card'); // the redrawn card, same request

        $this->assertSame([1, 'Card'], [(int) DB::table('transfers')->where('TransferID', $cash)->value('DriverReceipt'), DB::table('transfers')->where('TransferID', $cash)->value('DriverReceiptType')]);
        $this->assertSame(0, (int) DB::table('transfers')->where('TransferID', $prepaid)->value('DriverReceipt'));
    }

    public function test_drivers_see_the_tour_details_and_files_as_phprunner(): void
    {
        $this->emptyTables(['vehicles', 'drivers', 'vehicle_assignments', 'tours']);
        config(['services.phprunner.url' => 'https://old.example.test']);
        Storage::fake('phprunner_files');
        Storage::disk('phprunner_files')->put('corinth_ab12.pdf', '%PDF-1.4 corinth');
        Http::fake([
            'old.example.test/files/remote.pdf' => Http::response('%PDF-1.4 remote', 200, ['Content-Type' => 'application/pdf']),
            '*' => Http::response('<html>login</html>', 200, ['Content-Type' => 'text/html']),
        ]);
        $files = json_encode([
            ['name' => 'files/corinth_ab12.pdf', 'usrName' => 'Corinth Short Description.pdf', 'size' => 16, 'type' => 'application/pdf'],
            ['name' => 'files/remote.pdf', 'usrName' => 'Remote.pdf', 'size' => 1, 'type' => 'application/pdf'],
            ['name' => 'files/gone.pdf', 'usrName' => 'Gone.pdf', 'size' => 1, 'type' => 'application/pdf'],
        ]);
        $tour = DB::table('tours')->insertGetId(['TourName' => 'Ancient Corinth Half Day - MyAT', 'TourDescription' => '', 'TourDurationHours' => 5, 'Files' => $files], 'TourID');
        $me = $this->makeLegacyUser('Drivers');
        $job = $this->driverJob($me, 'Mine');
        DB::table('transfers')->where('TransferID', $job)->update(['To' => 'Ancient Corinth Half Day - MyAT', 'TransferType' => 'Tour']);
        $otherTour = $this->transfer($this->ours, ['CoachCompanyID' => 'VITO Mine', 'TransferDate' => Carbon::today(), 'TransferType' => 'Tour', 'To' => 'Meteora by train'])->TransferID;
        $arrival = $this->transfer($this->ours, ['CoachCompanyID' => 'VITO Mine', 'TransferDate' => Carbon::today(), 'TransferType' => 'Arrival', 'To' => 'Hotel Grande Bretagne'])->TransferID;
        $this->actingAs($me);

        // On every tour, as PHPRunner's 🔍 (even one with no tours row), not on transfers.
        Livewire::test(ListMyJobs::class)
            ->assertActionVisible(TestAction::make('tour')->table($job))
            ->assertActionVisible(TestAction::make('tour')->table($otherTour))
            ->assertActionHidden(TestAction::make('tour')->table($arrival));
        $html = (string) MyJobResource::tourHtml(VTransfer::query()->findOrFail($job));
        $this->assertStringContainsString('5 ώρες', $html);
        $this->assertStringContainsString('href="'.route('tour-files.show', [$tour, 0]).'" data-myat-pdf="Corinth Short Description.pdf"', $html);
        $this->assertStringContainsString('Δεν υπάρχουν ακόμα στοιχεία', (string) MyJobResource::tourHtml(VTransfer::query()->findOrFail($otherTour)));

        // Always from this site (Android saves it inside the session): this server's copy of
        // PHPRunner's files folder, else fetched from the PHPRunner site; a redirect only if that fails.
        $this->get(route('tour-files.show', [$tour, 0]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 remote', $this->get(route('tour-files.show', [$tour, 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent());
        $this->get(route('tour-files.show', [$tour, 2]))->assertRedirect('https://old.example.test/files/gone.pdf');
        $this->get(route('tour-files.show', [$tour, 5]))->assertNotFound();
        auth()->logout();
        $this->get(route('tour-files.show', [$tour, 0]))->assertForbidden();
    }

    public function test_drivers_confirm_they_read_the_day_by_its_number_of_jobs(): void
    {
        $this->emptyTables(['vehicles', 'drivers', 'vehicle_assignments', 'emails_sent']);
        $me = $this->makeLegacyUser('Drivers');
        $this->driverJob($me, 'Mine');
        $this->actingAs($me);
        $today = Carbon::today()->toDateString();

        Livewire::test(ListMyJobs::class)
            ->callAction('readReceipt', ['day' => $today, 'transfers' => 3])
            ->assertNotified('Λάθος αριθμός δρομολογίων');
        $this->assertSame(0, DB::table('emails_sent')->count());

        Livewire::test(ListMyJobs::class)
            ->callAction('readReceipt', ['day' => $today, 'transfers' => 1])
            ->assertNotified('Ευχαριστούμε, καταχωρήθηκε');
        $this->assertSame(1, DB::table('emails_sent')->whereDate('TransferDate', $today)->count());
        $this->assertSame('Read', DailyRecipient::source()->whereDate('TransferDate', $today)->value('SendStatus'));
    }

    public function test_drivers_enter_fuel_within_phprunner_dates(): void
    {
        $this->emptyTables(['fuel_register', 'vehicles', 'drivers']);
        $vehicle = DB::table('vehicles')->insertGetId(['VehicleName' => 'VITO', 'VehicleLicence' => 'IKE'], 'VehicleID');
        $me = $this->makeLegacyUser('Drivers');
        $driver = DB::table('drivers')->insertGetId(['Fullname' => 'Me', 'UserID' => $me->ID, 'Active' => 1], 'DriverID');
        $this->actingAs($me);

        Livewire::test(CreateMyFuel::class)
            ->fillForm(['VehicleID' => $vehicle, 'FuelDate' => Carbon::tomorrow()->toDateString(), 'FuelAmount' => 50])
            ->call('create')->assertHasFormErrors(['FuelDate']);
        Livewire::test(CreateMyFuel::class)
            ->fillForm(['VehicleID' => $vehicle, 'FuelDate' => Carbon::today()->toDateString(), 'FuelAmount' => 50])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame([$driver, $me->username], [(int) DB::table('fuel_register')->value('DriverID'), DB::table('fuel_register')->value('CreatedBy')]);

        DB::table('fuel_register')->insert(['VehicleID' => $vehicle, 'FuelDate' => Carbon::today(), 'FuelAmount' => 99, 'CreatedBy' => 'someone_else']);
        Livewire::test(ListMyFuel::class)->assertCountTableRecords(1);
    }

    public function test_driver_screens_follow_the_driver_groups(): void
    {
        $this->actingAs($this->makeLegacyUser('Drivers_Log'));
        $this->get('/portal/vehicle-log')->assertOk();
        $this->get('/portal/leave')->assertForbidden();
    }

    public function test_leave_is_for_drivers_hol(): void
    {
        $this->actingAs($this->makeLegacyUser('Drivers_Hol'));
        $this->get('/portal/leave')->assertOk();
        $this->get('/portal/vehicle-log')->assertForbidden();
    }

    public function test_a_partner_sees_and_edits_only_its_own_transfers(): void
    {
        $this->partner();
        $mine = $this->transfer($this->ours);
        $other = $this->transfer($this->theirs);

        Livewire::test(ListMyTransfers::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other]);
        $this->get("/portal/transfers/{$other->TransferID}")->assertNotFound();
        $this->get("/portal/transfers/{$mine->TransferID}")->assertOk();

        Livewire::test(EditMyTransfer::class, ['record' => $mine->TransferID])
            ->fillForm(['Status' => 'Cancelled', 'LeadName' => 'Mr Lead', 'Pax' => '9'])
            ->call('save')->assertHasNoFormErrors();
        $mine->refresh();
        $this->assertSame(['Cancelled', 'Mr Lead', '2'], [$mine->Status, $mine->LeadName, (string) $mine->Pax], 'Pax is read-only here');
        $this->assertSame(auth()->user()->username, $mine->ModifiedBy);

        Livewire::test(EditMyTransfer::class, ['record' => $mine->TransferID])
            ->fillForm(['TransferDate' => Carbon::today()->subDays(2)->toDateString()])
            ->call('save')->assertHasFormErrors(['TransferDate']);
    }

    public function test_booking_requests_belong_to_the_partner_and_follow_phprunner_date_rules(): void
    {
        $this->partner();
        DB::table('transfers_load')->insert(['cID_Customer' => $this->theirs, 'TransferDate' => Carbon::today()->addDays(5), 'From' => 'x', 'To' => 'y', 'Loaded' => 0]);
        $form = ['Pax' => '3', 'TransferType' => 'Arrival', 'TransferTime' => '11:00', 'From' => 'Airport', 'To' => 'Hotel'];

        Livewire::test(CreateBookingRequest::class)->fillForm($form + ['TransferDate' => Carbon::tomorrow()->toDateString()])
            ->call('create')->assertHasFormErrors(['TransferDate']);
        Livewire::test(CreateBookingRequest::class)->fillForm($form + ['TransferDate' => Carbon::today()->addDays(4)->toDateString()])
            ->call('create')->assertHasNoFormErrors();

        $mine = TransfersLoad::query()->where('cID_Customer', $this->ours)->firstOrFail();
        $this->assertSame([auth()->user()->username, 0], [$mine->Createdby, $mine->Loaded]);
        Livewire::test(ListBookingRequests::class)->assertCanSeeTableRecords([$mine])
            ->assertCountTableRecords(1);
    }

    public function test_files_of_other_customers_cannot_be_downloaded(): void
    {
        $this->partner();
        $mine = $this->transfer($this->ours);
        $other = $this->transfer($this->theirs);
        $myFile = DB::table('myat_transfers_files')->insertGetId(['TransferID' => $mine->TransferID, 'Flnm' => 'a.pdf', 'Attachment' => '%PDF-1.4 x']);
        $otherFile = DB::table('myat_transfers_files')->insertGetId(['TransferID' => $other->TransferID, 'Flnm' => 'b.pdf', 'Attachment' => '%PDF-1.4 y']);

        $this->get(route('transfer-files.download', $myFile))->assertOk();
        $this->get(route('transfer-files.download', $otherFile))->assertNotFound();
    }

    public function test_assignments_are_the_coach_users_own(): void
    {
        $this->partner();
        DB::table('counterparties')->where('CID', $this->ours)->update(['CoachName' => 'LS COACH']);
        $this->transfer($this->theirs, ['CoachCompanyID' => 'LS COACH', 'LeadName' => 'Assigned to me', 'TransferDate' => '2026-12-01']);
        $this->transfer($this->theirs, ['CoachCompanyID' => 'SOMEONE', 'LeadName' => 'Not mine', 'TransferDate' => '2026-12-01']);

        Livewire::test(MyAssignments::class)->assertSee('Assigned to me')->assertDontSee('Not mine');
    }

    public function test_partners_see_the_shared_files_of_their_assignments(): void
    {
        $this->partner();
        DB::table('counterparties')->where('CID', $this->ours)->update(['CoachName' => 'LS COACH']);
        $mine = $this->transfer($this->theirs, ['CoachCompanyID' => 'LS COACH', 'TransferDate' => '2026-12-01']);
        $shared = DB::table('optionvalues')->insertGetId(['Option' => 'TransferFile', 'Value' => 'Voucher', 'PartnerView' => 1], 'OptionID');
        $internal = DB::table('optionvalues')->insertGetId(['Option' => 'TransferFile', 'Value' => 'Invoice', 'PartnerView' => 0], 'OptionID');
        $voucher = DB::table('myat_transfers_files')->insertGetId(['TransferID' => $mine->TransferID, 'Flnm' => 'voucher.pdf', 'Type' => $shared, 'Attachment' => '%PDF-1.4 test'], 'ID');
        $invoice = DB::table('myat_transfers_files')->insertGetId(['TransferID' => $mine->TransferID, 'Flnm' => 'invoice.pdf', 'Type' => $internal, 'Attachment' => '%PDF-1.4 x'], 'ID');

        // PHPRunner myat_coach_files: only the types marked "Partners see it".
        Livewire::test(MyAssignments::class)->assertSee('voucher.pdf')->assertDontSee('invoice.pdf')
            // PDFs are saved through pdf-download.js on Android, like the Voucher.
            ->assertSeeHtml('data-myat-pdf="voucher.pdf"');
        $this->get(route('assignment-files.download', $voucher))->assertOk();
        $this->get(route('assignment-files.download', $invoice))->assertNotFound();

        // Coach companies have no right on these files in PHPRunner.
        $coach = $this->makeLegacyUser('Coach');
        DB::table('counterparties')->where('CID', $this->ours)->update(['UserID' => $coach->ID]);
        $this->actingAs($coach);
        Livewire::test(MyAssignments::class)->assertDontSee('voucher.pdf');
        $this->get(route('assignment-files.download', $voucher))->assertForbidden();
    }

    public function test_hotels_see_their_expenses_and_cannot_edit_transfers(): void
    {
        $user = $this->makeLegacyUser('Supplier_Hotel', ['SupplierID' => $this->ours]);
        $this->actingAs($user);
        $mine = $this->transfer($this->ours);
        $cancelled = $this->transfer($this->ours, ['Status' => 'Cancelled']);
        DB::table('transfer_charges')->insert([
            ['TransferID' => $mine->TransferID, 'ExpenseReason' => 'Minibar', 'Expense' => 25, 'ExpenseChargeCategory' => 1314],
            ['TransferID' => $cancelled->TransferID, 'ExpenseReason' => 'Ghost', 'Expense' => 40, 'ExpenseChargeCategory' => 1314],
        ]);

        Livewire::test(HotelCharges::class)->assertSee('Minibar')->assertDontSee('Ghost');
        $this->get("/portal/transfers/{$mine->TransferID}")->assertOk();
        $this->get("/portal/transfers/{$mine->TransferID}/edit")->assertForbidden();
        $this->get('/portal/booking-requests')->assertForbidden();
    }

    public function test_suppliers_edit_only_until_48_hours_before_pickup_as_phprunner(): void
    {
        $this->actingAs($this->makeLegacyUser('Supplier', ['SupplierID' => $this->ours]));
        // Dates from the database's clock: the rule is SQL, and the database may not be on Athens time.
        $db = DB::selectOne("SELECT DATE(NOW() + INTERVAL 30 HOUR) AS soonDate, DATE_FORMAT(NOW() + INTERVAL 30 HOUR, '%H:%i') AS soonTime, CURRENT_DATE AS today");
        $today = Carbon::parse($db->today);
        $soon = $this->transfer($this->ours, ['TransferDate' => $db->soonDate, 'TransferTime' => $db->soonTime]);
        $past = $this->transfer($this->ours, ['TransferDate' => $today->copy()->subDays(3)->toDateString()]);
        $later = $this->transfer($this->ours, ['TransferDate' => $today->copy()->addDays(3)->toDateString(), 'TransferTime' => '10:00']);
        // No real time: editable only while the date is more than 2 days away.
        $tbdNear = $this->transfer($this->ours, ['TransferDate' => $today->copy()->addDays(2)->toDateString(), 'TransferTime' => 'TBD']);
        $tbdFar = $this->transfer($this->ours, ['TransferDate' => $today->copy()->addDays(3)->toDateString(), 'TransferTime' => 'TBD']);

        if (! MyTransferResource::canEdit($later)) {
            $this->markTestSkipped('The Supplier group has no edit right on transfers in this copy.');
        }
        $this->assertFalse(MyTransferResource::canEdit($soon));
        $this->assertFalse(MyTransferResource::canEdit($past));
        $this->assertFalse(MyTransferResource::canEdit($tbdNear));
        $this->assertTrue(MyTransferResource::canEdit($tbdFar));
        $this->get("/portal/transfers/{$later->TransferID}/edit")->assertOk();
        $this->get("/portal/transfers/{$soon->TransferID}/edit")->assertForbidden();
        Livewire::test(ListMyTransfers::class)
            ->assertTableActionVisible('edit', $later)
            ->assertTableActionHidden('edit', $soon);
    }

    public function test_a_booking_request_is_added_with_its_products_and_files(): void
    {
        $this->partner();
        $product = DB::table('price_list')->insertGetId(['cid_Customer' => $this->ours, 'Category' => 'Transfer', 'CarType' => 'VAN', 'Product2' => 'Airport - Athens', 'PriceValue' => 55], 'ID');

        Livewire::test(CreateBookingRequest::class)
            ->fillForm([
                'Pax' => '2', 'TransferType' => 'Arrival', 'TransferTime' => '11:00', 'From' => 'Airport', 'To' => 'Hotel',
                'TransferDate' => Carbon::today()->addDays(5)->toDateString(),
                'priceLines' => [['Category' => 'Transfer', 'ProductCarType' => 'VAN', 'ProductID' => (string) $product, 'PriceValue' => 55]],
                'files' => [['upload' => [UploadedFile::fake()->create('voucher.pdf', 12, 'application/pdf')]]],
            ])
            ->call('create')->assertHasNoFormErrors();

        $load = TransfersLoad::query()->where('cID_Customer', $this->ours)->latest('LoadID')->firstOrFail();
        $this->assertSame([(string) $product, 55.0], [(string) $load->priceLines()->value('ProductID'), (float) $load->priceLines()->value('PriceValue')]);
        $this->assertSame('voucher.pdf', DB::table('myat_transfers_load_files')->where('TransferID', $load->LoadID)->value('Flnm'));

        // MyISAM tables keep their rows after the test: clean up.
        DB::table('price_list')->where('ID', $product)->delete();
        DB::table('price_list_load')->where('LoadID', $load->LoadID)->delete();
    }
}
