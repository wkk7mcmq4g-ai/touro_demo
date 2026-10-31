<?php

namespace Tests\Feature;

use App\Filament\Pages\PermissionsMatrix;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Δικαιώματα: change a group's masks on screen; they apply at once; «PHPRunner» puts them back. */
class PermissionsMatrixTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        parent::tearDown();
    }

    private function clear(): void
    {
        DB::table('MyAthensTransfersAPP_settings')->where('TABLENAME', Permissions::SETTING)->delete();
        Permissions::flush();
    }

    public function test_admin_changes_entry_rights_and_they_apply(): void
    {
        $admin = $this->makeLegacyUser('Admin');
        $entry = $this->makeLegacyUser('Entry');
        $file = config('permissions.Entry.transfers');
        $this->assertSame('AEDSPI', $file);

        $this->actingAs($admin);
        $page = Livewire::test(PermissionsMatrix::class)->assertOk()
            ->assertSee('Entry (office)')->assertSee('Operations')->assertSee('Προβολή')->assertSee('Πλήρης')
            ->assertDontSee('AEDSPI');
        $rows = collect($page->instance()->sections())->flatMap(fn ($s) => $s['rows'])->keyBy('name');
        $this->assertStringContainsString('Transfers', $rows['transfers']['label'], 'named after the menu');
        $this->assertSame('full', $rows['transfers']['level']);
        $this->assertSame('none', $rows['Dashboard']['level'] ?? $rows['dashboard']['level'] ?? 'none');

        // Transfers → Προβολή, Users & roles → Πλήρης; unknown names are ignored.
        $page->call('save', ['transfers' => 'view', 'MyAthensTransfersAPP_users' => 'full', 'not-a-screen' => 'full'])
            ->assertNotified('Αποθηκεύτηκε: 2 οθόνες για Entry (office)');

        Permissions::flush();
        $this->assertFalse(Permissions::allows($entry, 'transfers', 'edit'));
        $this->assertTrue(Permissions::allows($entry, 'transfers', 'view'));
        $this->assertTrue(Permissions::allows($entry, 'transfers', 'export'));
        $this->assertTrue(Permissions::allows($entry, 'MyAthensTransfersAPP_users', 'delete'));
        $this->assertSame(['Entry' => ['MyAthensTransfersAPP_users' => 'AEDSPI', 'transfers' => 'SP']], Permissions::overrides(), 'only the differences are kept');
        $this->assertSame($file, config('permissions.Entry.transfers'), 'the file itself is untouched');

        if (DB::getSchemaBuilder()->hasTable('myat_activity_log')) {
            $this->assertSame(1, DB::table('myat_activity_log')->where('TableName', 'permissions')->where('RecordID', 'Entry')->count());
        }

        // Back as in PHPRunner.
        Livewire::test(PermissionsMatrix::class)->call('save', ['transfers' => 'full', 'MyAthensTransfersAPP_users' => 'none']);
        Permissions::flush();
        $this->assertSame([], Permissions::overrides());
        $this->assertTrue(Permissions::allows($entry, 'transfers', 'edit'));
    }

    public function test_a_mask_that_is_not_one_of_the_steps_shows_as_custom_and_stays(): void
    {
        $this->actingAs($this->makeLegacyUser('Admin'));
        Permissions::saveGroup('Entry', ['transfers' => 'AES'] + config('permissions.Entry'));
        $page = Livewire::test(PermissionsMatrix::class);
        $row = collect($page->instance()->sections())->flatMap(fn ($s) => $s['rows'])->firstWhere('name', 'transfers');
        $this->assertSame('custom', $row['level']);
        $page->call('save', ['transfers' => 'custom']);
        Permissions::flush();
        $this->assertSame('AES', Permissions::mask('Entry', 'transfers'));
    }

    public function test_only_admins(): void
    {
        $this->actingAs($this->makeLegacyUser('Entry'));
        $this->get(PermissionsMatrix::getUrl())->assertForbidden();
    }

    public function test_an_admin_cannot_be_locked_out_of_it(): void
    {
        $this->actingAs($this->makeLegacyUser('Admin'));
        Permissions::saveGroup('Admin', array_map(fn () => '', config('permissions.Admin')));
        $this->get(PermissionsMatrix::getUrl())->assertOk();
    }
}
