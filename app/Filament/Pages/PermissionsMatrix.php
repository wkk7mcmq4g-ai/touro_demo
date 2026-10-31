<?php

namespace App\Filament\Pages;

use App\Enums\UserGroup;
use App\Support\ActivityLog;
use App\Support\Permissions;
use App\Support\PermissionScreens;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Δικαιώματα: what the office groups (Entry, Admin) may do on each screen of the side menu, in
 * three steps: Όχι, Προβολή (see and export), Πλήρης (also add, change, delete). Underneath these
 * are PHPRunner's masks: '' / 'SP' / 'AEDSPI'; a mask that is none of them (from the .phpr) shows
 * as «ειδικό» until a step is picked. Starts from config/permissions.php; changes are saved in the
 * settings table (Permissions::saveGroup) and apply at once. Admins only, and not through a mask,
 * so nobody can lock themselves out of this screen. Each save is one row in Ιστορικό ενεργειών.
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

    /** The groups that use the office app. */
    public const GROUPS = ['Entry', 'Admin'];

    /** The three steps and their masks. */
    public const LEVELS = ['none' => '', 'view' => 'SP', 'full' => 'AEDSPI'];

    #[Url]
    public string $group = 'Entry';

    public static function canAccess(): bool
    {
        return auth()->user()?->group() === UserGroup::Admin;
    }

    public function mount(): void
    {
        if (! in_array($this->group, self::GROUPS, true)) {
            $this->group = 'Entry';
        }
    }

    public function groupLabel(string $group): string
    {
        return UserGroup::tryFrom($group)?->getLabel() ?? $group;
    }

    public static function level(string $mask): string
    {
        $level = array_search(Permissions::clean($mask), self::LEVELS, true);

        return $level === false ? 'custom' : $level;
    }

    /** The side menu, group by group, with each screen's step now and in PHPRunner. */
    public function sections(): array
    {
        $now = Permissions::matrix()[$this->group] ?? [];
        $file = config('permissions.'.$this->group, []);
        $find = function (array $masks, string $name): string {
            foreach ($masks as $key => $mask) {
                if (strcasecmp($key, $name) === 0) {
                    return Permissions::clean((string) $mask);
                }
            }

            return '';
        };

        return array_map(fn (array $section): array => [
            'group' => $section['group'],
            'rows' => array_map(fn (array $row): array => $row + [
                'level' => self::level($find($now, $row['name'])),
                'file' => self::level($find($file, $row['name'])),
                'mask' => $find($now, $row['name']),
            ], $section['rows']),
        ], PermissionScreens::menu());
    }

    public function setGroup(string $group): void
    {
        if (in_array($group, self::GROUPS, true)) {
            $this->group = $group;
        }
    }

    /**
     * Save the chosen group's steps (permission name => none/view/full; «custom» rows are left as they are).
     *
     * @param  array<string, string>  $levels
     */
    public function save(array $levels): void
    {
        abort_unless(static::canAccess(), 403);
        $masks = Permissions::matrix()[$this->group] ?? [];
        $known = [];
        foreach (PermissionScreens::menu() as $section) {
            foreach ($section['rows'] as $row) {
                $known[$row['name']] = true;
            }
        }
        foreach (array_intersect_key($levels, $known) as $name => $level) {
            if (array_key_exists($level, self::LEVELS)) {
                $masks[$name] = self::LEVELS[$level];
            }
        }

        $changed = Permissions::saveGroup($this->group, $masks);
        if ($changed !== []) {
            ActivityLog::record('update', 'permissions', $this->group, $changed);
        }

        // The browser already shows the new state.
        $this->skipRender();

        Notification::make()->success()
            ->title($changed === [] ? 'Καμία αλλαγή' : 'Αποθηκεύτηκε: '.count($changed).' '.(count($changed) === 1 ? 'οθόνη' : 'οθόνες').' για '.$this->groupLabel($this->group))
            ->send();
    }
}
