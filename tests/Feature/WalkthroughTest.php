<?php

namespace Tests\Feature;

use App\Filament\Pages\Help;
use App\Support\UserSetting;
use App\Support\Walkthrough;
use Livewire\Livewire;
use Tests\TestCase;

/** Περιήγηση: a screen's tour on the first visit, opt-out, and again from Βοήθεια. */
class WalkthroughTest extends TestCase
{
    public function test_first_visit_seen_and_opt_out(): void
    {
        $this->actingAs($this->makeLegacyUser('Entry'));
        UserSetting::put(Walkthrough::SETTING, null); // the settings table is MyISAM: start clean

        // First visit: the Transfers tour starts by itself.
        $this->get('/admin/transfers')->assertOk()->assertSee('myat-tour-note', false)->assertSee('Διπλό κλικ για αλλαγή');

        // Closed (or finished) → seen: not again on that screen, still on others.
        $this->post(route('tour.state'), ['action' => 'seen', 'key' => 'transfers'])->assertNoContent();
        $this->get('/admin/transfers')->assertOk()->assertDontSee('myat-tour-note', false);
        $this->get('/admin')->assertOk()->assertSee('myat-tour-note', false);

        // Asked for from Βοήθεια (?tour=) it runs again.
        $this->get('/admin/transfers?tour=transfers')->assertOk()->assertSee('myat-tour-note', false);

        // «Να μην εμφανίζονται ξανά»: no tour starts by itself anywhere; ?tour= still works.
        $this->post(route('tour.state'), ['action' => 'off', 'key' => 'welcome'])->assertNoContent();
        $this->assertSame(['off' => true, 'seen' => ['transfers', 'welcome']], Walkthrough::state());
        $this->get('/admin/today')->assertOk()->assertDontSee('myat-tour-note', false);
        $this->get('/admin/today?tour=today')->assertOk()->assertSee('myat-tour-note', false);

        $this->post(route('tour.state'), ['action' => 'seen', 'key' => 'nope'])->assertNoContent();
        $this->post(route('tour.state'), ['action' => 'bad'])->assertSessionHasErrors('action');
        UserSetting::put(Walkthrough::SETTING, null);
    }

    public function test_tours_in_the_manual(): void
    {
        $this->actingAs($this->makeLegacyUser('Entry'));
        UserSetting::put(Walkthrough::SETTING, null); // the settings table is MyISAM: start clean
        Walkthrough::markSeen('welcome');

        Livewire::test(Help::class, ['topic' => 'tours'])->assertOk()
            ->assertSee('Γνωριμία με την εφαρμογή')->assertSee('την έχετε δει')->assertSee('Σήμερα (κινητό)')
            ->assertSee('/admin/transfers?tour=transfers', false)
            ->call('setToursOn', false);
        $this->assertTrue(Walkthrough::state()['off']);

        Livewire::test(Help::class, ['topic' => 'tours'])->call('setToursOn', true);
        $this->assertFalse(Walkthrough::state()['off']);
        $this->assertSame(['welcome'], Walkthrough::state()['seen']);
        UserSetting::put(Walkthrough::SETTING, null);
    }

    public function test_not_for_logged_out_or_portal(): void
    {
        $this->post(route('tour.state'), ['action' => 'off'])->assertForbidden();
        $this->actingAs($this->makeLegacyUser('Drivers'));
        $this->assertNull(Walkthrough::forRequest());
    }
}
