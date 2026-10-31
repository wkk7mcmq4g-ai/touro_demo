<?php

namespace App\Support;

use Filament\Facades\Filament;
use ReflectionClass;
use Throwable;

/**
 * Which screens of the app use each PHPRunner permission name, for the Δικαιώματα screen
 * ("transfers" → "Transfers", "Σήμερα", …). Read from the screens' own code: a resource's
 * `$permissionTable`, `Permissions::allows(…, 'name', …)` and `->may('name', …)` calls.
 */
class PermissionScreens
{
    private const PANELS = ['admin' => '', 'portal' => 'Portal: '];

    /** @return array<string, list<string>> PHPRunner name (lower case) => screen labels */
    public static function labels(): array
    {
        $map = [];
        foreach (self::PANELS as $id => $prefix) {
            try {
                $panel = Filament::getPanel($id);
            } catch (Throwable) {
                continue;
            }
            foreach ([...$panel->getResources(), ...$panel->getPages()] as $class) {
                $names = self::names($class);
                if ($names === []) {
                    continue;
                }
                $label = self::label($class);
                foreach ($names as $name) {
                    $map[strtolower($name)][] = $prefix.$label;
                }
            }
        }

        return array_map(fn (array $l): array => array_values(array_unique($l)), $map);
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

    private static function label(string $class): string
    {
        try {
            $label = $class::getNavigationLabel();
        } catch (Throwable) {
            $label = '';
        }

        return $label !== '' ? $label : class_basename($class);
    }
}
