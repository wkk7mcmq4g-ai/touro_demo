<?php

namespace App\Filament\Pages;

use App\Enums\UserGroup;
use App\Support\ActivityLog;
use App\Support\Permissions;
use App\Support\PermissionScreens;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Δικαιώματα: what each user group may do on each screen, as PHPRunner's permission masks
 * (A add, E edit, D delete, S view, P print/export, I import). Starts from config/permissions.php
 * (ported from the .phpr); changes are saved in the settings table (Permissions::saveGroup) and
 * apply at once. «PHPRunner» puts a row (or the whole group) back to the file. Admins only, and
 * not through a mask, so nobody can lock themselves out of this screen. Each save is one row in
 * Ιστορικό ενεργειών.
 */
class PermissionsMatrix extends Page
{
    protected string $view = 'filament.pages.permissions-matrix';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 91;

    protected static ?string $navigationLabel = 'Δικαιώματα';

    protected static ?string $title = 'Δικαιώματα';

    protected static ?string $slug = 'permissions';

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url]
    public string $group = 'Entry';

    public static function canAccess(): bool
    {
        return auth()->user()?->group() === UserGroup::Admin;
    }

    public function mount(): void
    {
        if (! in_array($this->group, $this->groups(), true)) {
            $this->group = 'Entry';
        }
    }

    /** @return list<string> the groups of the file, Admin and Entry first */
    public function groups(): array
    {
        $groups = array_keys(config('permissions', []));
        usort($groups, fn (string $a, string $b): int => [$this->rank($a), $a] <=> [$this->rank($b), $b]);

        return $groups;
    }

    private function rank(string $group): int
    {
        return match ($group) {
            'Admin' => 0, 'Entry' => 1, '<Default>' => 9, default => 5,
        };
    }

    public function groupLabel(string $group): string
    {
        return $group === '<Default>' ? 'Άλλες ομάδες (<Default>)' : (UserGroup::tryFrom($group)?->getLabel() ?? $group);
    }

    /** Everything the matrix shows for the chosen group, handed to Alpine. */
    public function matrix(): array
    {
        $file = config('permissions', []);
        $now = Permissions::matrix();
        $labels = PermissionScreens::labels();

        // Every screen name any group has, so a group can be given a screen it doesn't have yet.
        $names = [];
        foreach ($file as $tables) {
            foreach (array_keys($tables) as $name) {
                $names[strtolower($name)] ??= $name;
            }
        }
        ksort($names);

        $rows = [];
        foreach ($names as $name) {
            $rows[] = [
                'name' => $name,
                'screens' => $labels[strtolower($name)] ?? [],
                'mask' => Permissions::clean((string) ($now[$this->group][$name] ?? '')),
                'file' => Permissions::clean((string) ($file[$this->group][$name] ?? '')),
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$a['screens'] === [] ? 1 : 0, strtolower($a['screens'][0] ?? $a['name'])]
            <=> [$b['screens'] === [] ? 1 : 0, strtolower($b['screens'][0] ?? $b['name'])]);

        return ['group' => $this->group, 'rows' => $rows, 'letters' => str_split(Permissions::LETTERS)];
    }

    public function setGroup(string $group): void
    {
        if (in_array($group, $this->groups(), true)) {
            $this->group = $group;
        }
    }

    /** Save the chosen group's masks (table => letters). */
    public function save(array $masks): void
    {
        abort_unless(static::canAccess(), 403);
        $known = [];
        foreach (config('permissions', []) as $tables) {
            foreach (array_keys($tables) as $name) {
                $known[$name] = true;
            }
        }
        $masks = array_map(fn ($m): string => Permissions::clean((string) $m), array_intersect_key($masks, $known));

        $changed = Permissions::saveGroup($this->group, $masks);
        if ($changed !== []) {
            ActivityLog::record('update', 'permissions', $this->group, $changed);
        }

        // The browser already shows the new state (keeps search and filter as they were).
        $this->skipRender();

        Notification::make()->success()
            ->title($changed === [] ? 'Καμία αλλαγή' : 'Αποθηκεύτηκε: '.count($changed).' '.(count($changed) === 1 ? 'οθόνη' : 'οθόνες').' για '.$this->groupLabel($this->group))
            ->send();
    }
}
