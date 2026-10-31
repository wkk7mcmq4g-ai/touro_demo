<?php

namespace App\Support;

use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use ReflectionClass;
use Throwable;

/**
 * The office screens (admin panel side menu) and the PHPRunner permission name each one is checked
 * against, for Settings → Δικαιώματα. Read from the screens' own code: a resource's
 * `$permissionTable`, `Permissions::allows(…, 'name', …)` and `->may('name', …)`.
 */
class PermissionScreens
{
    /**
     * The side menu, group by group: one row per permission name, named after the screens using it
     * ("transfers" → "Transfers · Σήμερα · Ημερήσιο πλάνο").
     *
     * @return list<array{group: string, rows: list<array{name: string, label: string}>}>
     */
    public static function menu(): array
    {
        try {
            $panel = Filament::getPanel('admin');
        } catch (Throwable) {
            return [];
        }

        $order = array_values(array_map(fn ($g): string => $g instanceof NavigationGroup ? (string) $g->getLabel() : (string) $g, $panel->getNavigationGroups()));
        $items = [];
        foreach ([...$panel->getResources(), ...$panel->getPages()] as $class) {
            $names = self::names($class);
            $label = self::call($class, 'getNavigationLabel');
            if ($names === [] || $label === '' || ! self::inMenu($class)) {
                continue;
            }
            $group = self::call($class, 'getNavigationGroup') ?: 'Γενικά';
            $sort = (int) (self::call($class, 'getNavigationSort') ?: 999);
            foreach ($names as $name) {
                $items[] = compact('name', 'label', 'group', 'sort');
            }
        }

        usort($items, function (array $a, array $b) use ($order): int {
            $ga = array_search($a['group'], $order, true);
            $gb = array_search($b['group'], $order, true);

            return [$ga === false ? 99 : $ga, $a['sort'], $a['label']] <=> [$gb === false ? 99 : $gb, $b['sort'], $b['label']];
        });

        // One row per permission name, in the group of its first screen.
        $rows = [];
        foreach ($items as $item) {
            $key = strtolower($item['name']);
            if (! isset($rows[$key])) {
                $rows[$key] = ['name' => $item['name'], 'group' => $item['group'], 'labels' => []];
            }
            $rows[$key]['labels'][] = $item['label'];
        }

        $menu = [];
        foreach ($rows as $row) {
            $menu[$row['group']][] = ['name' => $row['name'], 'label' => implode(' · ', array_unique($row['labels']))];
        }

        return array_map(fn (string $group, array $rows): array => ['group' => $group, 'rows' => $rows], array_keys($menu), $menu);
    }

    /** @return list<string> */
    private static function names(string $class): array
    {
        try {
            $source = (string) file_get_contents((new ReflectionClass($class))->getFileName());
        } catch (Throwable) {
            return [];
        }
        preg_match_all("/\\\$permissionTable\\s*=\\s*'([^']+)'|Permissions::allows\\([^,]+,\\s*'([^']+)'|->may\\('([^']+)'/", $source, $m);

        return array_values(array_unique(array_filter([...$m[1], ...$m[2], ...$m[3]])));
    }

    /** Screens put on the menu (not the ones kept off it, like Access Log). */
    private static function inMenu(string $class): bool
    {
        try {
            $property = (new ReflectionClass($class))->getProperty('shouldRegisterNavigation');

            return (bool) $property->getValue();
        } catch (Throwable) {
            return true;
        }
    }

    private static function call(string $class, string $method): string
    {
        try {
            return (string) ($class::$method() ?? '');
        } catch (Throwable) {
            return '';
        }
    }
}
