<?php

namespace App\Support;

use App\Enums\UserGroup;
use App\Models\MyatProject;
use App\Models\MyatTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Εργασίες: projects with tasks on a Kanban board (tables myat_projects, myat_tasks, ...).
 * Admins create, change and delete projects and see them all. Each project has members
 * (myat_project_members: office users or drivers) who see it and create and change its tasks;
 * drivers do that from the portal. Anyone else only works the tasks given to them (move them
 * along, subtasks, comments, files). Until the members table exists, everyone in the office is a
 * member of every project and drivers of none (as before).
 */
class Tasks
{
    /** Kanban columns, in order: key => [label, colour]. */
    public const STATUSES = [
        'todo' => ['Να γίνει', '#64748b'],
        'doing' => ['Σε εξέλιξη', '#0096ff'],
        'review' => ['Έλεγχος', '#f59e0b'],
        'done' => ['Ολοκληρώθηκε', '#10b981'],
    ];

    public const PRIORITIES = [
        'critical' => ['Κρίσιμη', '#dc2626'],
        'high' => ['Υψηλή', '#f97316'],
        'medium' => ['Μεσαία', '#0ea5e9'],
        'low' => ['Χαμηλή', '#94a3b8'],
    ];

    public const COLORS = ['#0096ff', '#8b5cf6', '#ec4899', '#ef4444', '#f97316', '#eab308', '#10b981', '#14b8a6', '#64748b', '#08345a'];

    public const STARRED = 'myat.tasks.starred';

    /** Files up to this size (kept in the database like the transfer files). */
    public const MAX_FILE_KB = 10240;

    public static function tablesExist(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasTable('myat_tasks');
    }

    public static function canManageProjects(): bool
    {
        return auth()->user()?->group() === UserGroup::Admin;
    }

    public static function membersEnabled(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasTable('myat_project_members');
    }

    /**
     * The projects the signed-in user is a member of (Admins: all of them).
     *
     * @return list<int>
     */
    public static function memberProjectIds(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }
        if (self::canManageProjects() || (! self::membersEnabled() && $user->group()?->usesBackOffice())) {
            return MyatProject::query()->pluck('ID')->map(fn ($id): int => (int) $id)->all();
        }
        if (! self::membersEnabled()) {
            return [];
        }

        return DB::table('myat_project_members')->where('Username', (string) $user->username)
            ->pluck('ProjectID')->map(fn ($id): int => (int) $id)->all();
    }

    public static function isMember(int $project): bool
    {
        return in_array($project, self::memberProjectIds(), true);
    }

    /** @return list<string> a project's members (usernames) */
    public static function members(int $project): array
    {
        return self::membersEnabled()
            ? DB::table('myat_project_members')->where('ProjectID', $project)->orderBy('Username')->pluck('Username')->map(fn ($u): string => (string) $u)->all()
            : [];
    }

    /** Set a project's members (Admins only); unknown usernames are dropped. */
    public static function setMembers(int $project, array $usernames): void
    {
        abort_unless(self::canManageProjects(), 403);
        if (! self::membersEnabled()) {
            return;
        }
        $usernames = array_values(array_intersect(array_unique(array_map('strval', $usernames)), array_keys(self::people())));
        DB::transaction(function () use ($project, $usernames): void {
            DB::table('myat_project_members')->where('ProjectID', $project)->delete();
            DB::table('myat_project_members')->insert(array_map(fn (string $u): array => ['ProjectID' => $project, 'Username' => $u], $usernames));
        });
    }

    /** The people tasks can be given to: active office and driver logins, username => name. */
    public static function people(): array
    {
        return array_merge(...array_values(self::peopleByGroup()));
    }

    /** @return array{Γραφείο: array<string, string>, Οδηγοί: array<string, string>} */
    public static function peopleByGroup(): array
    {
        return once(function (): array {
            $users = User::query()->where('active', 1)->orderBy('fullname')->get(['ID', 'username', 'fullname', 'groupid'])
                ->filter(fn (User $u): bool => filled($u->username) && ($u->group()?->usesBackOffice() || $u->group()?->isDriver()));
            $names = fn ($list): array => $list->mapWithKeys(fn (User $u): array => [(string) $u->username => $u->fullname ?: (string) $u->username])->all();

            return [
                'Γραφείο' => $names($users->filter(fn (User $u): bool => (bool) $u->group()?->usesBackOffice())),
                'Οδηγοί' => $names($users->filter(fn (User $u): bool => (bool) $u->group()?->isDriver())),
            ];
        });
    }

    /** Drivers see and work their own tasks in the portal (Οι εργασίες μου). */
    public static function isDriver(): bool
    {
        return (bool) auth()->user()?->group()?->isDriver();
    }

    public static function initials(string $name): string
    {
        // First letter of the first two words, skipping brackets and the like: "George (demo)" → GD.
        preg_match_all('/\p{L}[\p{L}\p{M}\'.-]*/u', $name, $m);

        $initials = mb_strtoupper(collect($m[0])->take(2)->map(fn (string $w): string => mb_substr($w, 0, 1))->implode(''));
        // Without accents (Ά → Α), as Greek capitals are written.
        $initials = class_exists(\Normalizer::class) ? preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($initials, \Normalizer::FORM_D)) : $initials;

        return $initials ?: '?';
    }

    /** @return list<int> the user's starred projects */
    public static function starred(): array
    {
        return array_values(array_map('intval', (array) UserSetting::get(self::STARRED, [])));
    }

    public static function toggleStar(int $project): void
    {
        $list = self::starred();
        UserSetting::put(self::STARRED, in_array($project, $list, true) ? array_values(array_diff($list, [$project])) : [...$list, $project]);
    }

    /** @return array<int, array{total: int, done: int}> per project */
    public static function progress(): array
    {
        return DB::table('myat_tasks')->selectRaw("ProjectID, COUNT(*) AS total, SUM(Status = 'done') AS done")->groupBy('ProjectID')->get()
            ->mapWithKeys(fn ($r): array => [(int) $r->ProjectID => ['total' => (int) $r->total, 'done' => (int) $r->done]])->all();
    }

    /** @return array<int, list<string>> task => assignee usernames */
    public static function assignees(array $taskIds): array
    {
        return $taskIds === [] ? [] : DB::table('myat_task_assignees')->whereIn('TaskID', $taskIds)->orderBy('Username')->get()
            ->groupBy('TaskID')->map(fn ($rows): array => $rows->pluck('Username')->map(fn ($u): string => (string) $u)->all())->all();
    }

    public static function markdown(?string $text): HtmlString
    {
        return new HtmlString(Str::markdown((string) $text, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    }

    /** A comment: text escaped, line breaks kept, @[Name](username) shown as a highlighted name. */
    public static function comment(string $body): HtmlString
    {
        $html = nl2br(e($body));
        $html = preg_replace_callback('/@\[([^\]]{1,80})\]\(([^)\s]{1,255})\)/u', fn (array $m): string => '<span class="myat-mention" title="'.$m[2].'">@'.$m[1].'</span>', $html);

        return new HtmlString((string) $html);
    }

    /** Usernames @mentioned in a comment. */
    public static function mentions(string $body): array
    {
        preg_match_all('/@\[[^\]]{1,80}\]\(([^)\s]{1,255})\)/u', $body, $m);

        return array_values(array_unique($m[1]));
    }

    public static function project(int $id): MyatProject
    {
        return MyatProject::query()->findOrFail($id);
    }

    public static function nextSort(int $project, string $status): int
    {
        return (int) MyatTask::query()->where('ProjectID', $project)->where('Status', $status)->max('Sort') + 1;
    }
}
