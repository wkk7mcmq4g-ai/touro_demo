<?php

namespace App\Filament\Portal\Pages;

use App\Filament\Concerns\WorksOnTasks;
use App\Models\MyatProject;
use App\Models\MyatTask;
use App\Support\Tasks;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Drivers: their tasks (Εργασίες), as cards: the ones given to them, and every task of the projects
 * they are a member of. A task opens in the same panel the office uses. In a member project the
 * driver changes everything and can add new tasks («Νέα εργασία»); otherwise it is limited: move it
 * along (Σε εξέλιξη, Ολοκληρώθηκε), tick subtasks, comment and add photos or files.
 */
class MyTasks extends Page
{
    use WorksOnTasks;

    protected string $view = 'filament.portal.my-tasks';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Δρομολόγια';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Εργασίες';

    protected static ?string $title = 'Οι εργασίες μου';

    protected static ?string $slug = 'tasks';

    #[Url(as: 'task')]
    public ?int $openTask = null;

    /** The project being looked at (one of the driver's), or null for the start page. */
    #[Url]
    public ?int $project = null;

    public static function canAccess(): bool
    {
        return Tasks::isDriver() && Tasks::tablesExist();
    }

    /** Open tasks given to the driver (what they have to do), not everything in their projects. */
    public static function getNavigationBadge(): ?string
    {
        $n = (new static)->taskScope()->where('Status', '<>', 'done')->whereExists(fn ($q) => $q->from('myat_task_assignees')
            ->whereColumn('TaskID', 'myat_tasks.ID')->where('Username', (string) auth()->user()?->username))->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public function mount(): void
    {
        if ($this->project && ! isset($this->myProjects()[$this->project])) {
            $this->project = null;
        }
        if ($this->openTask && ! $this->taskScope()->whereKey($this->openTask)->exists()) {
            $this->openTask = null;
        }
    }

    public function getTitle(): string
    {
        return $this->project ? ($this->myProjects()[$this->project] ?? 'Εργασίες') : (static::$title ?? 'Εργασίες');
    }

    /**
     * The driver's projects as cards (start page): open tasks, how many are theirs, progress.
     *
     * @return list<array<string, mixed>>
     */
    public function projectCards(): array
    {
        $ids = array_keys($this->myProjects());
        if ($ids === []) {
            return [];
        }
        $me = (string) auth()->user()?->username;
        $stats = DB::table('myat_tasks')->whereIn('ProjectID', $ids)
            ->selectRaw("ProjectID, COUNT(*) AS total, SUM(Status = 'done') AS done, SUM(Status <> 'done' AND DueDate < CURDATE()) AS overdue")
            ->selectRaw("SUM(Status <> 'done' AND EXISTS (SELECT 1 FROM myat_task_assignees a WHERE a.TaskID = myat_tasks.ID AND a.Username = ?)) AS mine", [$me])
            ->groupBy('ProjectID')->get()->keyBy('ProjectID');

        return MyatProject::query()->whereIn('ID', $ids)->orderBy('Sort')->orderBy('Name')->get()->map(function (MyatProject $p) use ($stats): array {
            $s = $stats[$p->ID] ?? null;
            $total = (int) ($s->total ?? 0);
            $done = (int) ($s->done ?? 0);

            return ['id' => $p->ID, 'name' => $p->Name, 'emoji' => $p->Emoji, 'color' => $p->Color ?: '#0096ff', 'description' => (string) $p->Description,
                'total' => $total, 'open' => $total - $done, 'done' => $done, 'overdue' => (int) ($s->overdue ?? 0), 'mine' => (int) ($s->mine ?? 0),
                'pct' => $total ? (int) round($done / $total * 100) : 0, 'url' => static::getUrl(['project' => $p->ID])];
        })->all();
    }

    /** Tasks given to this driver, and all tasks of their projects; in projects that aren't archived. */
    protected function taskScope(): Builder
    {
        $mine = Tasks::memberProjectIds();

        return MyatTask::query()
            ->where(fn (Builder $q) => $q
                ->whereExists(fn ($e) => $e->from('myat_task_assignees')->whereColumn('TaskID', 'myat_tasks.ID')->where('Username', (string) auth()->user()?->username))
                ->when($mine !== [], fn (Builder $q) => $q->orWhereIn('myat_tasks.ProjectID', $mine)))
            ->whereExists(fn ($q) => $q->from('myat_projects')->whereColumn('myat_projects.ID', 'myat_tasks.ProjectID')->where('Archived', 0));
    }

    /** Full rights on the open task only in a project the driver is a member of. */
    protected function limited(): bool
    {
        $project = $this->openTask ? MyatTask::query()->whereKey($this->openTask)->value('ProjectID') : null;

        return ! ($project && Tasks::isMember((int) $project));
    }

    /** @return array<int, string> the driver's projects (not archived), for «Νέα εργασία» */
    public function myProjects(): array
    {
        return MyatProject::query()->whereIn('ID', Tasks::memberProjectIds())->where('Archived', 0)->orderBy('Name')->get(['ID', 'Name', 'Emoji'])
            ->mapWithKeys(fn (MyatProject $p): array => [$p->ID => trim($p->Emoji.' '.$p->Name)])->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newTask')
                ->label('Νέα εργασία')->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => $this->myProjects() !== [])
                ->modalHeading('Νέα εργασία')
                ->modalSubmitActionLabel('Δημιουργία')
                ->schema(fn (): array => [
                    Select::make('project')->label('Έργο')->options($this->myProjects())->required()
                        ->default($this->project ?? (count($this->myProjects()) === 1 ? array_key_first($this->myProjects()) : null)),
                    TextInput::make('title')->label('Τίτλος')->required()->maxLength(250)->placeholder('π.χ. Λάστιχο στο VITO 2022'),
                    Textarea::make('description')->label('Περιγραφή')->rows(3)->maxLength(20000),
                    Select::make('priority')->label('Προτεραιότητα')->options(array_map(fn (array $p): string => $p[0], Tasks::PRIORITIES))->default('medium')->required(),
                    DatePicker::make('due')->label('Προθεσμία'),
                    Select::make('assignees')->label('Υπεύθυνοι')->multiple()->searchable()
                        ->options(fn (): array => Tasks::peopleByGroup())
                        ->default([(string) auth()->user()->username])
                        ->helperText('Σε ποιον ανατίθεται: εσάς, άλλον οδηγό ή κάποιον από το γραφείο.'),
                ])
                ->action(function (array $data): void {
                    $project = (int) $data['project'];
                    abort_unless(Tasks::isMember($project) && isset($this->myProjects()[$project]), 403);
                    $task = MyatTask::query()->create([
                        'ProjectID' => $project, 'Title' => trim((string) $data['title']), 'Description' => (string) ($data['description'] ?? ''),
                        'Status' => 'todo', 'Priority' => isset(Tasks::PRIORITIES[$data['priority'] ?? '']) ? $data['priority'] : 'medium',
                        'DueDate' => $data['due'] ?: null, 'Sort' => Tasks::nextSort($project, 'todo'), 'CreatedBy' => (string) auth()->user()->username,
                    ]);
                    $people = array_keys(Tasks::people());
                    $assignees = array_values(array_intersect(array_unique(array_map('strval', (array) ($data['assignees'] ?? []))), $people));
                    DB::table('myat_task_assignees')->insert(array_map(fn (string $u): array => ['TaskID' => $task->ID, 'Username' => $u], $assignees));
                    $this->openTask = $task->ID;
                    Notification::make()->title('Η εργασία δημιουργήθηκε')->success()->send();
                }),
        ];
    }

    /** @return array{open: list<array>, done: list<array>} open by due date; the last 10 finished */
    public function cards(): array
    {
        $today = Carbon::today();
        // In a project: its tasks. Start page of a driver with projects: only the tasks given to them
        // (the projects are shown as cards above). Otherwise: everything in scope (given to them).
        $mineOnly = ! $this->project && $this->myProjects() !== [];
        $query = fn () => $this->taskScope()
            ->when($this->project, fn (Builder $q) => $q->where('myat_tasks.ProjectID', $this->project))
            ->when($mineOnly, fn (Builder $q) => $q->whereExists(fn ($e) => $e->from('myat_task_assignees')
                ->whereColumn('TaskID', 'myat_tasks.ID')->where('Username', (string) auth()->user()?->username)))
            ->with('project:ID,Name,Emoji,Color')
            ->select('myat_tasks.*')
            ->selectSub(fn ($q) => $q->from('myat_task_subtasks')->selectRaw('COUNT(*)')->whereColumn('TaskID', 'myat_tasks.ID'), 'sub_total')
            ->selectSub(fn ($q) => $q->from('myat_task_subtasks')->selectRaw('COALESCE(SUM(Done), 0)')->whereColumn('TaskID', 'myat_tasks.ID'), 'sub_done')
            ->selectSub(fn ($q) => $q->from('myat_task_comments')->selectRaw('COUNT(*)')->whereColumn('TaskID', 'myat_tasks.ID'), 'comments_count')
            ->selectSub(fn ($q) => $q->from('myat_task_files')->selectRaw('COUNT(*)')->whereColumn('TaskID', 'myat_tasks.ID'), 'files_count');

        $card = fn (MyatTask $t): array => [
            'id' => $t->ID, 'title' => $t->Title, 'status' => isset(Tasks::STATUSES[$t->Status]) ? $t->Status : 'todo',
            'priority' => isset(Tasks::PRIORITIES[$t->Priority]) ? $t->Priority : 'medium',
            'due' => $t->DueDate, 'overdue' => $t->DueDate && $t->Status !== 'done' && $t->DueDate->lt($today),
            'today' => (bool) $t->DueDate?->isSameDay($today), 'tomorrow' => (bool) $t->DueDate?->isSameDay($today->copy()->addDay()),
            'project' => trim(($t->project?->Emoji ?? '').' '.($t->project?->Name ?? '')), 'color' => $t->project?->Color ?: '#0096ff',
            'transfer' => $t->TransferID, 'description' => trim(strip_tags((string) $t->Description)),
            'subTotal' => (int) $t->sub_total, 'subDone' => (int) $t->sub_done, 'comments' => (int) $t->comments_count, 'files' => (int) $t->files_count,
            'completedAt' => $t->CompletedAt?->format('d/m H:i'),
        ];

        return [
            'open' => $query()->where('Status', '<>', 'done')->orderByRaw('DueDate IS NULL, DueDate')->orderBy('ID')->get()->map($card)->all(),
            'done' => $query()->where('Status', 'done')->orderByDesc('CompletedAt')->limit(10)->get()->map($card)->all(),
        ];
    }

    /** The big button on a card: Να γίνει → Σε εξέλιξη, then → Ολοκληρώθηκε. */
    public function advance(int $id): void
    {
        $task = $this->task($id);
        $next = match ($task->Status) {
            'done' => null,
            'todo' => 'doing',
            default => 'done',
        };
        if ($next) {
            $task->Status = $next;
            $task->Sort = Tasks::nextSort($task->ProjectID, $next);
            $task->save();
            Notification::make()->title($next === 'done' ? 'Μπράβο, ολοκληρώθηκε!' : 'Η εργασία ξεκίνησε')->success()->send();
        }
    }
}
