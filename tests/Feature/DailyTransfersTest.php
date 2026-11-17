<?php

namespace Tests\Feature;

use App\Filament\Resources\DailyTransfers\Pages\ListDailyTransfers;
use App\Filament\Resources\Transfers\Actions\TransferActions;
use App\Filament\Widgets\Dashboard\NeedsAttention;
use App\Mail\DailyTransfers;
use App\Models\DailyRecipient;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/** "Αποστολή Transfers": the day's jobs to each driver and guide by e-mail or Telegram. */
class DailyTransfersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyTables(['transfers', 'vehicles', 'drivers', 'vehicle_assignments', 'counterparties', 'emails_sent', 'telegram_messages', 'optionvalues']);
        DB::table('optionvalues')->insert(['Option' => 'EmailCC', 'Value' => 'office@example.test']);
        $this->actingAs($this->makeLegacyUser('Admin'));
    }

    private function driverWithJobs(string $name, ?int $telegram, int $jobs): void
    {
        $vehicle = DB::table('vehicles')->insertGetId(['VehicleName' => "VAN {$name}", 'VehicleLicence' => 'IKE'], 'VehicleID');
        $driver = DB::table('drivers')->insertGetId(['Fullname' => $name, 'Email' => strtolower($name).'@example.test', 'TelegramID' => $telegram, 'Active' => 1, 'MobilePhone' => '6971234567'], 'DriverID');
        DB::table('vehicle_assignments')->insert(['VehicleID' => $vehicle, 'DriverID' => $driver, 'AssignmentDate' => Carbon::today()]);
        for ($i = 0; $i < $jobs; $i++) {
            DB::table('transfers')->insert(['ImportDate' => Carbon::today(), 'TransferDate' => Carbon::today(), 'TransferTime' => "1{$i}:00", 'TransferType' => 'Arrival',
                'From' => 'Airport', 'To' => 'Hotel', 'CoachCompanyID' => "VAN {$name}", 'Status' => 'Pending', 'LeadName' => "Lead {$name} {$i}",
                'PassengerName' => "Pax A\nPax B", 'LesseeName' => 'x']);
        }
    }

    public function test_drivers_with_jobs_today_are_listed_and_emailed(): void
    {
        Mail::fake();
        $this->driverWithJobs('Nikos', null, 2);
        $this->driverWithJobs('Kostas', null, 1);

        // Opens on tomorrow (George, 2026-11-17); these jobs are today's.
        Livewire::test(ListDailyTransfers::class)->assertSet('activeTab', 'd1')->assertDontSee('Nikos');

        $page = Livewire::test(ListDailyTransfers::class)->set('activeTab', 'd0')->assertSee('Nikos')->assertSee('Kostas')
            ->assertSeeHtml('data-myat-imm="enter"'); // full screen + zoom
        $recipients = DailyRecipient::source()->orderBy('Fullname')->get();
        $this->assertSame([1, 2], $recipients->pluck('Transfers')->all());

        $page->callTableBulkAction('emailSelected', $recipients, data: ['withPassengers' => true])->assertNotified();
        Mail::assertSent(DailyTransfers::class, 2);
        Mail::assertSent(DailyTransfers::class, fn (DailyTransfers $mail): bool => $mail->hasTo('nikos@example.test')
            && $mail->hasBcc('office@example.test') && $mail->jobs->count() === 2 && str_contains($mail->render(), 'Pax B')
            && str_starts_with($mail->envelope()->subject, 'Δρομολόγια ') && str_contains($mail->envelope()->subject, '2 transfers'));
    }

    public function test_read_is_recorded_like_phprunner(): void
    {
        $this->driverWithJobs('Nikos', null, 1);
        $nikos = DailyRecipient::source()->firstOrFail();

        Livewire::test(ListDailyTransfers::class)->set('activeTab', 'd0')->callAction(TestAction::make('read')->table($nikos));
        $this->assertSame('Read', DailyRecipient::source()->firstOrFail()->SendStatus);
        $this->assertSame((int) $nikos->ID, (int) DB::table('emails_sent')->value('aID'));
    }

    public function test_telegram_is_sent_only_when_switched_on_and_logged(): void
    {
        $this->driverWithJobs('Nikos', 555, 1);
        $nikos = DailyRecipient::source()->firstOrFail();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);

        config(['services.telegram.enabled' => false]);
        Livewire::test(ListDailyTransfers::class)->set('activeTab', 'd0')->callAction([TestAction::make('sms')->table($nikos), TestAction::make('sendTelegram')]);
        Http::assertNothingSent();

        config(['services.telegram.enabled' => true, 'services.telegram.token' => 'TEST']);
        Livewire::test(ListDailyTransfers::class)->set('activeTab', 'd0')->callAction([TestAction::make('sms')->table($nikos), TestAction::make('sendTelegram')]);
        Http::assertSent(fn ($request) => $request['chat_id'] == 555 && str_contains($request['text'], 'Lead Nikos 0'));
        $this->assertSame([77, 'out'], [(int) DB::table('telegram_messages')->value('telegram_msg_id'), DB::table('telegram_messages')->value('direction')]);
    }

    public function test_sms_window_has_the_day_text_copy_and_whatsapp_like_transfers(): void
    {
        $this->driverWithJobs('Nikos', null, 2);
        $nikos = DailyRecipient::source()->firstOrFail();

        $sms = $nikos->sms();
        $this->assertSame('6971234567', $sms['phone']);
        $this->assertStringContainsString('*Συνολικά Δρομολόγια:* 2', $sms['text']);
        $this->assertStringNotContainsString("\r", $sms['text']);

        $page = Livewire::test(ListDailyTransfers::class)->set('activeTab', 'd0')
            ->assertActionVisible(TestAction::make('sms')->table($nikos))
            ->assertActionHidden([TestAction::make('sms')->table($nikos), TestAction::make('sendTelegram')]) // no Telegram linked
            ->mountAction(TestAction::make('sms')->table($nikos))
            ->assertOk();
        $this->assertStringContainsString('Lead Nikos 1', $page->get('mountedActions.0.data.text'));
        $this->assertSame('https://wa.me/306971234567?text=a%0Ab', TransferActions::whatsAppUrl('697 123 4567', "a\nb"));
        $this->assertNull(TransferActions::whatsAppUrl('', 'x'));
    }

    public function test_entry_users_cannot_send(): void
    {
        $this->actingAs($this->makeLegacyUser('Entry'));
        $this->get('/admin/send-transfers')->assertForbidden();
    }

    public function test_dashboard_link_opens_the_first_unread_day_with_only_the_unread(): void
    {
        $this->assertSame(['d0', 'd1', 'd4', null, null, null], [
            ListDailyTransfers::tabFor(Carbon::today()), ListDailyTransfers::tabFor(Carbon::tomorrow()->toDateString()),
            ListDailyTransfers::tabFor(Carbon::today()->addDays(4)), ListDailyTransfers::tabFor(Carbon::today()->addDays(5)),
            ListDailyTransfers::tabFor(Carbon::yesterday()), ListDailyTransfers::tabFor(null),
        ]);

        $this->driverWithJobs('Nikos', null, 1);
        $this->driverWithJobs('Kostas', null, 1);
        $kostas = DailyRecipient::source()->where('Fullname', 'Kostas')->firstOrFail();
        Livewire::test(ListDailyTransfers::class)->set('activeTab', 'd0')->callAction(TestAction::make('read')->table($kostas));

        $html = Livewire::test(NeedsAttention::class)->html();
        $this->assertStringContainsString('send-transfers?tab=d0&amp;filters%5BSendStatus%5D%5Bvalues%5D%5B0%5D=Not%20read', $html);

        Livewire::withQueryParams(['tab' => 'd0', 'filters' => ['SendStatus' => ['values' => ['Not read']]]])
            ->test(ListDailyTransfers::class)->assertSee('Nikos')->assertDontSee('Kostas');
    }
}
