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
        $before = Permissions::mask('Entry', 'transfers');
        $this->assertStringContainsString('E', $before);

        $this->actingAs($admin);
        $page = Livewire::test(PermissionsMatrix::class, ['group' => 'Entry'])->assertOk()
            ->assertSee('Δικαιώματα')->assertSee('Entry (office)');
        $rows = collect($page->instance()->matrix()['rows'])->keyBy('name');
        $this->assertContains('Transfers', $rows['transfers']['screens'], 'screen labels come from the code');
        $this->assertSame($before, $rows['transfers']['mask']);

        // Take "edit" off transfers for Entry, give it Dashboard view.
        $masks = $rows->map(fn ($r) => $r['mask'])->all();
        $masks['transfers'] = 'S';
        $masks['Dashboard'] = 'sP';
        $masks['not-a-screen'] = 'AEDSPI';
        $page->call('save', $masks)->assertNotified('Αποθηκεύτηκε: 2 οθόνες για Entry (office)');

        Permissions::flush();
        $this->assertFalse(Permissions::allows($entry, 'transfers', 'edit'));
        $this->assertTrue(Permissions::allows($entry, 'transfers', 'view'));
        $this->assertSame('SP', Permissions::mask('Entry', 'Dashboard'));
        $this->assertSame(['Entry' => ['Dashboard' => 'SP', 'transfers' => 'S']], Permissions::overrides(), 'only the differences are kept');
        $this->assertSame($before, config('permissions.Entry.transfers'), 'the file itself is untouched');

        // One row in Ιστορικό ενεργειών (when the table exists).
        if (DB::getSchemaBuilder()->hasTable('myat_activity_log')) {
            $this->assertSame(1, DB::table('myat_activity_log')->where('TableName', 'permissions')->where('RecordID', 'Entry')->count());
        }

        // Back to PHPRunner: saving the file's masks removes the changes.
        $masks['transfers'] = $before;
        $masks['Dashboard'] = config('permissions.Entry.Dashboard', '');
        Livewire::test(PermissionsMatrix::class, ['group' => 'Entry'])->call('save', $masks);
        Permissions::flush();
        $this->assertSame([], Permissions::overrides());
        $this->assertTrue(Permissions::allows($entry, 'transfers', 'edit'));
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
