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

    public static function canAccess(): bool
    {
        return Tasks::isDriver() && Tasks::tablesExist();
    }

    public static function getNavigationBadge(): ?string
    {
        $n = (new static)->taskScope()->where('Status', '<>', 'done')->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public function mount(): void
    {
        if ($this->openTask && ! $this->taskScope()->whereKey($this->openTask)->exists()) {
            $this->openTask = null;
        }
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
                        ->default(count($this->myProjects()) === 1 ? array_key_first($this->myProjects()) : null),
                    TextInput::make('title')->label('Τίτλος')->required()->maxLength(250)->placeholder('π.χ. Λάστιχο στο VITO 2022'),
                    Textarea::make('description')->label('Περιγραφή')->rows(3)->maxLength(20000),
                    Select::make('priority')->label('Προτεραιότητα')->options(array_map(fn (array $p): string => $p[0], Tasks::PRIORITIES))->default('medium')->required(),
                    DatePicker::make('due')->label('Προθεσμία'),
                ])
                ->action(function (array $data): void {
                    $project = (int) $data['project'];
                    abort_unless(Tasks::isMember($project) && isset($this->myProjects()[$project]), 403);
                    $task = MyatTask::query()->create([
                        'ProjectID' => $project, 'Title' => trim((string) $data['title']), 'Description' => (string) ($data['description'] ?? ''),
                        'Status' => 'todo', 'Priority' => isset(Tasks::PRIORITIES[$data['priority'] ?? '']) ? $data['priority'] : 'medium',
                        'DueDate' => $data['due'] ?: null, 'Sort' => Tasks::nextSort($project, 'todo'), 'CreatedBy' => (string) auth()->user()->username,
                    ]);
                    DB::table('myat_task_assignees')->insert(['TaskID' => $task->ID, 'Username' => (string) auth()->user()->username]);
                    $this->openTask = $task->ID;
                    Notification::make()->title('Η εργασία δημιουργήθηκε')->success()->send();
                }),
        ];
    }

    /** @return array{open: list<array>, done: list<array>} open by due date; the last 10 finished */
    public function cards(): array
    {
        $today = Carbon::today();
        $query = fn () => $this->taskScope()->with('project:ID,Name,Emoji,Color')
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
