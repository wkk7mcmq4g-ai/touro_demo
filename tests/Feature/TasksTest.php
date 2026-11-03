<?php

namespace Tests\Feature;

use App\Filament\Pages\Tasks\MyTasks;
use App\Filament\Pages\Tasks\ProjectBoard;
use App\Filament\Pages\Tasks\Projects;
use App\Models\MyatProject;
use App\Models\MyatTask;
use App\Support\Tasks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Tests\TestCase;

/** Εργασίες: projects, Kanban, the task panel and "Οι εργασίες μου". */
class TasksTest extends TestCase
{
    private const TABLES = ['myat_projects', 'myat_tasks', 'myat_task_assignees', 'myat_task_subtasks', 'myat_task_comments', 'myat_task_files', 'myat_project_members'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyTables(self::TABLES);
    }

    protected function tearDown(): void
    {
        DB::table('MyAthensTransfersAPP_settings')->where('TABLENAME', Tasks::STARRED)->delete();
        parent::tearDown();
    }

    public function test_admin_creates_a_project_and_works_its_tasks_on_the_board(): void
    {
        $admin = $this->makeLegacyUser('Admin', ['fullname' => 'Άρης Μπιλίκτσης']);
        $entry = $this->makeLegacyUser('Entry', ['fullname' => 'Maria Office']);
        $this->actingAs($admin);

        Livewire::test(Projects::class)->assertOk()->assertSee('Δεν υπάρχουν έργα')
            ->callAction('create', ['Name' => 'Στόλος', 'Emoji' => '🚐', 'Color' => '#10b981', 'Description' => 'ΚΤΕΟ'])
            ->assertRedirect();
        $project = MyatProject::query()->sole();
        $this->assertSame(['Στόλος', '🚐', '#10b981', $admin->username], [$project->Name, $project->Emoji, $project->Color, $project->CreatedBy]);

        $board = Livewire::test(ProjectBoard::class, ['project' => $project->ID])->assertOk()->assertSee('Στόλος')
            ->call('createTask', 'todo', 'ΚΤΕΟ Vito')
            ->call('createTask', 'todo', 'Ασφάλεια')
            ->call('createTask', 'doing', 'Service');
        [$ktep, $insurance, $service] = MyatTask::query()->orderBy('ID')->get()->all();
        $this->assertSame([1, 2, 1], [$ktep->Sort, $insurance->Sort, $service->Sort]);

        // dragged to "Σε εξέλιξη", above Service
        $board->call('moveTask', $insurance->ID, 'doing', [$insurance->ID, $service->ID]);
        $this->assertSame(['doing', 1], [$insurance->fresh()->Status, $insurance->fresh()->Sort]);
        $this->assertSame(2, $service->fresh()->Sort);

        // the panel
        $board->call('open', $ktep->ID)->assertSet('openTask', $ktep->ID)
            ->call('saveField', 'Priority', 'high')
            ->call('saveField', 'DueDate', '2026-10-20')
            ->call('saveField', 'Description', "**Ραντεβού**\n\n<script>x</script>")
            ->call('toggleAssignee', $entry->username)
            ->call('addSubtask', 'Ραντεβού')->call('addSubtask', 'Παράβολο')
            ->call('addComment', "Το αναλαμβάνεις @[Maria Office]({$entry->username});")
            ->set('uploads', [UploadedFile::fake()->createWithContent('ktep.txt', 'hello')])
            ->assertSee('ktep.txt')->assertSee('@Maria Office')
            ->assertSeeHtml('<strong>Ραντεβού</strong>')->assertDontSeeHtml('<script>x</script>');
        $ktep->refresh();
        $this->assertSame(['high', '2026-10-20'], [$ktep->Priority, $ktep->DueDate->toDateString()]);
        $this->assertSame([$entry->username], $ktep->assigneeUsernames());
        $this->assertSame('hello', DB::table('myat_task_files')->value('Attachment'));
        $sub = DB::table('myat_task_subtasks')->where('Title', 'Ραντεβού')->value('ID');
        $board->call('toggleSubtask', $sub);
        $this->assertSame(1, (int) DB::table('myat_task_subtasks')->where('ID', $sub)->value('Done'));

        // done → completion time; back → cleared
        $board->call('saveField', 'Status', 'done');
        $this->assertNotNull($ktep->fresh()->CompletedAt);
        $board->call('saveField', 'Status', 'todo');
        $this->assertNull($ktep->fresh()->CompletedAt);

        // a transfer number that doesn't exist is refused
        $board->call('saveField', 'TransferID', '999999')->assertHasErrors('transfer');

        // the card shows it all; search and filters
        $cards = collect($board->instance()->tasks())->keyBy('id');
        $this->assertSame(['subTotal' => 2, 'subDone' => 1, 'comments' => 1, 'files' => 1], array_intersect_key($cards[$ktep->ID], array_flip(['subTotal', 'subDone', 'comments', 'files'])));
        $this->assertSame('MO', $cards[$ktep->ID]['people'][0]['initials']);
        $this->assertSame([$ktep->ID], array_column($board->set('search', 'ktεo')->set('search', 'ΚΤΕΟ')->instance()->tasks(), 'id'));
        $this->assertSame([$ktep->ID], array_column($board->set('search', '')->set('who', $entry->username)->instance()->tasks(), 'id'));
        $this->assertCount(2, $board->set('who', 'none')->instance()->tasks());

        // Entry: sees "my tasks", works the task, but can't manage the project or delete others' tasks
        $this->actingAs($entry);
        $mine = Livewire::test(MyTasks::class)->assertOk()->assertSee('ΚΤΕΟ Vito')->assertDontSee('Ασφάλεια');
        $this->assertSame('high', array_key_first($mine->instance()->groups()));
        Carbon::setTestNow('2026-10-26 10:00');
        $this->assertSame('1', MyTasks::getNavigationBadge());
        Carbon::setTestNow();
        $entryBoard = Livewire::test(ProjectBoard::class, ['project' => $project->ID, 'openTask' => $ktep->ID])
            ->assertActionHidden('edit')
            ->call('addComment', 'ok');
        $this->assertSame(2, DB::table('myat_task_comments')->count());
        $entryBoard->call('deleteTask')->assertForbidden();
        Livewire::test(Projects::class)->assertActionHidden('create')->call('setArchived', $project->ID, true)->assertForbidden();

        // a task of another project can't be reached from this board
        $other = MyatProject::query()->create(['Name' => 'Άλλο']);
        $foreign = MyatTask::query()->create(['ProjectID' => $other->ID, 'Title' => 'x']);
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->call('open', $foreign->ID)->assertNotFound();

        // admin deletes the task with all its pieces
        $this->actingAs($admin);
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->set('openTask', $ktep->ID)->call('deleteTask');
        foreach (['myat_task_assignees', 'myat_task_subtasks', 'myat_task_comments', 'myat_task_files'] as $table) {
            $this->assertSame(0, DB::table($table)->where('TaskID', $ktep->ID)->count(), $table);
        }
    }

    public function test_starred_projects_and_files(): void
    {
        $user = $this->makeLegacyUser('Entry');
        $this->actingAs($user);
        $p = MyatProject::query()->create(['Name' => 'Οχήματα', 'Emoji' => '🚌']);
        DB::table('myat_project_members')->insert(['ProjectID' => $p->ID, 'Username' => $user->username]);
        $task = MyatTask::query()->create(['ProjectID' => $p->ID, 'Title' => 't']);
        $file = DB::table('myat_task_files')->insertGetId(['TaskID' => $task->ID, 'Flnm' => 'a.pdf', 'Attachment' => '%PDF-1.4 test', 'Mime' => 'application/pdf']);

        Livewire::test(Projects::class)->call('toggleStar', $p->ID);
        $this->assertSame([$p->ID], Tasks::starred());
        $this->assertContains('🚌 Οχήματα', array_map(fn ($i) => $i->getLabel(), Projects::getNavigationItems()));

        $this->get(route('task-files.download', $file))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        auth()->logout();
        $this->get(route('task-files.download', $file))->assertForbidden();
    }

    public function test_drivers_get_tasks_and_work_them_in_the_portal(): void
    {
        $admin = $this->makeLegacyUser('Admin');
        $driver = $this->makeLegacyUser('Drivers', ['fullname' => 'Kostas Driver']);
        $other = $this->makeLegacyUser('Drivers');
        $p = MyatProject::query()->create(['Name' => 'Στόλος', 'Emoji' => '🚐']);
        $wash = MyatTask::query()->create(['ProjectID' => $p->ID, 'Title' => 'Πλύσιμο', 'Status' => 'todo', 'CreatedBy' => $admin->username]);
        $notMine = MyatTask::query()->create(['ProjectID' => $p->ID, 'Title' => 'Άλλο']);

        // the office gives it to a driver: drivers are in the picker, under their own heading
        $this->actingAs($admin);
        $this->assertArrayHasKey($driver->username, Tasks::peopleByGroup()['Οδηγοί']);
        Livewire::test(ProjectBoard::class, ['project' => $p->ID])->set('openTask', $wash->ID)
            ->call('toggleAssignee', $driver->username)->call('addSubtask', 'Εσωτερικά')
            ->assertSee('Οδηγοί');

        // the driver: only their own tasks, limited panel
        $this->actingAs($driver);
        $this->assertTrue(\App\Filament\Portal\Pages\MyTasks::canAccess());
        $this->assertSame('1', \App\Filament\Portal\Pages\MyTasks::getNavigationBadge());
        $page = Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->assertOk()->assertSee('Πλύσιμο')->assertDontSee('Άλλο')
            ->call('open', $wash->ID)->assertSee('Εσωτερικά')
            ->call('saveField', 'Status', 'doing')
            ->call('toggleSubtask', DB::table('myat_task_subtasks')->value('ID'))
            ->call('addComment', 'Ξεκίνησα')
            ->set('uploads', [UploadedFile::fake()->createWithContent('photo.jpg', 'jpg')]);
        $this->assertSame('doing', $wash->fresh()->Status);
        $this->assertSame(1, (int) DB::table('myat_task_subtasks')->value('Done'));
        $this->assertSame(1, DB::table('myat_task_files')->where('Username', $driver->username)->count());

        // the big button on the card: Ολοκληρώθηκε
        Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->assertSee('Ολοκληρώθηκε')->call('advance', $wash->ID);
        $this->assertSame('done', $wash->fresh()->Status);
        $wash->update(['Status' => 'doing']);

        // ...but not the office's part
        $fresh = fn () => Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->set('openTask', $wash->ID);
        $fresh()->call('saveField', 'Title', 'x')->assertForbidden();
        $fresh()->call('toggleAssignee', $other->username)->assertForbidden();
        $fresh()->call('addSubtask', 'x')->assertForbidden();
        $fresh()->call('deleteTask')->assertForbidden();
        $this->assertSame('Πλύσιμο', $wash->fresh()->Title);
        Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->call('open', $notMine->ID)->assertNotFound();

        // files: theirs to download; another driver's task's files are not
        $file = DB::table('myat_task_files')->value('ID');
        $this->get(route('task-files.download', $file))->assertOk();
        $this->actingAs($other);
        $this->get(route('task-files.download', $file))->assertForbidden();
        $this->assertNull(\App\Filament\Portal\Pages\MyTasks::getNavigationBadge());

        // the office isn't a driver: no portal tasks page
        $this->actingAs($admin);
        $this->assertFalse(\App\Filament\Portal\Pages\MyTasks::canAccess());
    }

    public function test_project_members_see_and_work_the_project_others_only_their_tasks(): void
    {
        $admin = $this->makeLegacyUser('Admin');
        $member = $this->makeLegacyUser('Entry', ['fullname' => 'Member Office']);
        $other = $this->makeLegacyUser('Entry', ['fullname' => 'Other Office']);
        $driver = $this->makeLegacyUser('Drivers', ['fullname' => 'Nikos Driver']);
        $project = MyatProject::query()->create(['Name' => 'Συντήρηση', 'Emoji' => '🔧']);
        $hidden = MyatProject::query()->create(['Name' => 'Λογιστήριο']);

        // Admin sets the members in the project settings.
        $this->actingAs($admin);
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])
            ->callAction('edit', data: ['Name' => 'Συντήρηση', 'Emoji' => '🔧', 'Color' => '#0096ff', 'members' => [$member->username, $driver->username]])
            ->assertHasNoActionErrors();
        $this->assertEqualsCanonicalizing([$member->username, $driver->username], Tasks::members($project->ID));
        $this->assertCount(2, Livewire::test(Projects::class)->instance()->projects()['active'], 'Admins see every project');

        // A member sees the project (not the other one) and adds tasks.
        $this->actingAs($member);
        $this->assertSame(['Συντήρηση'], array_column(Livewire::test(Projects::class)->instance()->projects()['active'], 'name'));
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->call('createTask', 'todo', 'Αλλαγή λαδιών');
        $oil = MyatTask::query()->where('Title', 'Αλλαγή λαδιών')->firstOrFail();
        Livewire::test(ProjectBoard::class, ['project' => $hidden->ID])->assertForbidden();

        // Not a member: no project, no board, unless a task was given to them; then only that task, limited.
        $this->actingAs($other);
        $this->assertSame([], Livewire::test(Projects::class)->instance()->projects()['active']);
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->assertForbidden();
        DB::table('myat_task_assignees')->insert(['TaskID' => $oil->ID, 'Username' => $other->username]);
        $second = MyatTask::query()->create(['ProjectID' => $project->ID, 'Title' => 'Not for you']);
        $board = Livewire::test(ProjectBoard::class, ['project' => $project->ID])->assertOk();
        $this->assertSame([$oil->ID], array_column($board->instance()->tasks(), 'id'));
        $board->call('open', $second->ID)->assertNotFound();
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->call('createTask', 'todo', 'Nope')->assertForbidden();
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->set('openTask', $oil->ID)->call('saveField', 'Title', 'Changed')->assertForbidden();
        Livewire::test(ProjectBoard::class, ['project' => $project->ID])->set('openTask', $oil->ID)->call('saveField', 'Status', 'doing');
        $this->assertSame(['Αλλαγή λαδιών', 'doing'], [$oil->fresh()->Title, $oil->fresh()->Status]);
    }

    public function test_a_driver_member_adds_and_works_tasks_from_the_portal(): void
    {
        $driver = $this->makeLegacyUser('Drivers', ['fullname' => 'Nikos Driver']);
        $project = MyatProject::query()->create(['Name' => 'Οχήματα', 'Emoji' => '🚐']);
        $other = MyatProject::query()->create(['Name' => 'Γραφείο']);
        $officeTask = MyatTask::query()->create(['ProjectID' => $other->ID, 'Title' => 'Office only']);
        $teamTask = MyatTask::query()->create(['ProjectID' => $project->ID, 'Title' => 'Πλύσιμο']);
        $this->actingAs($driver);

        // Not a member yet: no «Νέα εργασία», nothing to see.
        Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->assertActionHidden('newTask');

        DB::table('myat_project_members')->insert(['ProjectID' => $project->ID, 'Username' => $driver->username]);
        $page = Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->assertActionVisible('newTask')
            ->callAction('newTask', data: ['project' => $project->ID, 'title' => 'Λάστιχο στο VITO', 'description' => 'Πίσω δεξιά', 'priority' => 'high', 'due' => null])
            ->assertHasNoActionErrors();
        $new = MyatTask::query()->where('Title', 'Λάστιχο στο VITO')->firstOrFail();
        $this->assertSame([$project->ID, 'todo', 'high', $driver->username], [$new->ProjectID, $new->Status, $new->Priority, $new->CreatedBy]);
        $this->assertSame([$driver->username], $new->assigneeUsernames());

        // Start page: their projects as cards, and below only the tasks given to them.
        $start = Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->assertSee('Οχήματα')->assertSee('Ανατεθειμένες σε εσάς');
        $this->assertSame([$project->ID], array_column($start->instance()->projectCards(), 'id'));
        $this->assertSame(['Λάστιχο στο VITO'], array_column($start->instance()->cards()['open'], 'title'));
        // In the project: all its tasks, not other projects'.
        $titles = array_column(Livewire::withQueryParams(['project' => $project->ID])->test(\App\Filament\Portal\Pages\MyTasks::class)
            ->assertSee('Όλα τα έργα')->instance()->cards()['open'], 'title');
        $this->assertEqualsCanonicalizing(['Λάστιχο στο VITO', 'Πλύσιμο'], $titles, 'all tasks of their project, not other projects');
        $this->assertSame('1', \App\Filament\Portal\Pages\MyTasks::getNavigationBadge(), 'badge = open tasks given to them');

        // A new task can go to someone else.
        $office = $this->makeLegacyUser('Entry', ['fullname' => 'Maria Office']);
        Once::flush(); // the people list is read once per request
        Livewire::withQueryParams(['project' => $project->ID])->test(\App\Filament\Portal\Pages\MyTasks::class)
            ->callAction('newTask', data: ['project' => $project->ID, 'title' => 'Παραγγελία λαδιών', 'priority' => 'medium', 'assignees' => [$office->username]])
            ->assertHasNoActionErrors();
        $this->assertSame([$office->username], MyatTask::query()->where('Title', 'Παραγγελία λαδιών')->firstOrFail()->assigneeUsernames());

        // Full rights in their project: change the title of a task not given to them.
        Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->set('openTask', $teamTask->ID)->call('saveField', 'Title', 'Πλύσιμο οχημάτων');
        $this->assertSame('Πλύσιμο οχημάτων', $teamTask->fresh()->Title);
        Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->call('open', $officeTask->ID)->assertNotFound();
        Livewire::test(\App\Filament\Portal\Pages\MyTasks::class)->callAction('newTask', data: ['project' => $other->ID, 'title' => 'x', 'priority' => 'medium'])
            ->assertHasActionErrors(['project']);
    }
}
