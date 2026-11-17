<?php

namespace Tests\Feature;

use App\Filament\Resources\Transfers\TransferResource;
use App\Models\Transfer;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PermissionsTest extends TestCase
{
    public function test_admin_can_manage_users(): void
    {
        $this->actingAs($this->makeLegacyUser('Admin'))
            ->get('/admin/users')
            ->assertOk()
            ->assertSee('Users');
    }

    public function test_office_staff_cannot_manage_users(): void
    {
        $this->actingAs($this->makeLegacyUser('Entry'))
            ->get('/admin/users')
            ->assertForbidden();
    }

    public function test_masks_follow_the_phprunner_project(): void
    {
        $entry = $this->makeLegacyUser('Entry');
        $supplier = $this->makeLegacyUser('Supplier');

        // Entry: full rights on transfers. Supplier: edit/search/print only ("ESP").
        $this->assertTrue($entry->may('transfers', 'create'));
        $this->assertTrue($supplier->may('transfers', 'edit'));
        $this->assertFalse($supplier->may('transfers', 'create'));
        $this->assertFalse($supplier->may('transfers', 'delete'));

        // PHPRunner table names are case-insensitive.
        $this->assertSame(Permissions::mask('Admin', 'PaymentsReceived'), Permissions::mask('Admin', 'paymentsreceived'));
    }

    public function test_admin_dashboard_shows_sales(): void
    {
        $this->actingAs($this->makeLegacyUser('Admin'));

        $this->get('/admin')->assertOk()
            ->assertSee('Σήμερα')
            ->assertSee('Χρειάζονται προσοχή')
            ->assertSee('Πωλήσεις μήνα');
    }

    public function test_office_dashboard_hides_sales(): void
    {
        $this->actingAs($this->makeLegacyUser('Entry'));

        $this->get('/admin')->assertOk()
            ->assertSee('Σήμερα')
            ->assertDontSee('Πωλήσεις μήνα');
    }

    /**
     * Filament 5.11.2 checks pages opened by their address through get*AuthorizationResponse(),
     * not can*(): the mask must still decide (UsesPhpRunnerPermissions).
     */
    public function test_pages_opened_by_their_address_follow_the_mask(): void
    {
        $id = DB::table('transfers')->insertGetId(['TransferDate' => now()->toDateString(), 'TransferType' => 'Arrival', 'From' => 'A', 'To' => 'B'], 'TransferID');
        $transfer = Transfer::findOrFail($id);
        $this->actingAs($this->makeLegacyUser('Entry'));

        Permissions::saveGroup('Entry', ['transfers' => 'SP']);
        Permissions::flush();
        $this->get(TransferResource::getUrl('index'))->assertOk();
        $this->get(TransferResource::getUrl('create'))->assertForbidden();
        $this->get(TransferResource::getUrl('edit', ['record' => $transfer]))->assertForbidden();
        $this->assertFalse(TransferResource::getEditAuthorizationResponse($transfer)->allowed());
        $this->assertFalse(TransferResource::getCreateAuthorizationResponse()->allowed());
        $this->assertTrue(TransferResource::getViewAnyAuthorizationResponse()->allowed());

        Permissions::saveGroup('Entry', ['transfers' => 'AEDSPI']);
        Permissions::flush();
        $this->assertTrue(TransferResource::getEditAuthorizationResponse($transfer)->allowed());
        $this->get(TransferResource::getUrl('edit', ['record' => $transfer]))->assertOk();
    }
}
