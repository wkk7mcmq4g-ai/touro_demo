<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checks the PHPRunner permission masks: config/permissions.php (ported from the .phpr), with the
 * changes made on Settings → Δικαιώματα on top. Those changes are kept in the settings table
 * (TYPE 100, no USERNAME, TABLENAME `myat.permissions`, SEARCH = {"group": {"table": "mask"}}),
 * only where they differ from the file, so "Επαναφορά" simply drops them.
 *
 * Usage: Permissions::allows($user, 'transfers', 'edit')
 */
class Permissions
{
    public const LETTERS = 'AEDSPI';

    public const SETTING = 'myat.permissions';

    /** The PHPRunner settings table (as in TableLayouts / UserSetting). */
    private const SETTINGS_TABLE = 'MyAthensTransfersAPP_settings';

    /** @var array<string, array<string, string>>|null the changes, read once per request */
    private static ?array $overrides = null;

    /** Maps Laravel/Filament ability names to PHPRunner mask letters. */
    public const ABILITIES = [
        'viewAny' => 'S',
        'view' => 'S',
        'list' => 'S',
        'search' => 'S',
        'create' => 'A',
        'add' => 'A',
        'replicate' => 'A',
        'update' => 'E',
        'edit' => 'E',
        'delete' => 'D',
        'deleteAny' => 'D',
        'export' => 'P',
        'print' => 'P',
        'import' => 'I',
    ];

    public static function mask(?string $group, string $table): string
    {
        $matrix = self::matrix();
        $groupTable = $matrix[$group] ?? $matrix['<Default>'] ?? [];

        // PHPRunner table names are case-insensitive (e.g. PaymentsReceived).
        foreach ($groupTable as $name => $mask) {
            if (strcasecmp($name, $table) === 0) {
                return $mask;
            }
        }

        return '';
    }

    public static function allows(?User $user, string $table, string $ability): bool
    {
        if (! $user) {
            return false;
        }

        $letter = self::ABILITIES[$ability] ?? strtoupper($ability);

        return str_contains(self::mask($user->group()?->value ?? (string) $user->groupid, $table), $letter);
    }

    /** @return array<string, array<string, string>> the masks in force: the file, with the saved changes on top */
    public static function matrix(): array
    {
        $matrix = config('permissions', []);
        foreach (self::overrides() as $group => $tables) {
            foreach ($tables as $table => $mask) {
                $matrix[$group][$table] = $mask;
            }
        }

        return $matrix;
    }

    /** @return array<string, array<string, string>> the changes saved on the Δικαιώματα screen */
    public static function overrides(): array
    {
        if (self::$overrides === null) {
            self::$overrides = [];
            try {
                $json = DB::table(self::SETTINGS_TABLE)
                    ->where(['TYPE' => TableLayouts::TYPE, 'TABLENAME' => self::SETTING])
                    ->where(fn ($q) => $q->whereNull('USERNAME')->orWhere('USERNAME', ''))
                    ->value('SEARCH');
                $data = is_string($json) ? json_decode($json, true) : null;
                foreach (is_array($data) ? $data : [] as $group => $tables) {
                    foreach (is_array($tables) ? $tables : [] as $table => $mask) {
                        if (is_string($mask)) {
                            self::$overrides[(string) $group][(string) $table] = self::clean($mask);
                        }
                    }
                }
            } catch (Throwable) {
                // No settings table (yet): the file alone.
            }
        }

        return self::$overrides;
    }

    /**
     * Save one group's masks. Only those that differ from the file are kept.
     *
     * @param  array<string, string>  $masks  table => mask
     * @return array<string, array{0: string, 1: string}> what changed: table => [before, after]
     */
    public static function saveGroup(string $group, array $masks): array
    {
        $file = config('permissions.'.$group, []);
        $before = self::matrix()[$group] ?? [];
        $overrides = self::overrides();
        $mine = [];
        $changed = [];
        foreach ($masks as $table => $mask) {
            $mask = self::clean((string) $mask);
            if ($mask !== self::clean((string) ($file[$table] ?? ''))) {
                $mine[$table] = $mask;
            }
            if ($mask !== self::clean((string) ($before[$table] ?? ''))) {
                $changed[$table] = [(string) ($before[$table] ?? ''), $mask];
            }
        }
        if ($mine === []) {
            unset($overrides[$group]);
        } else {
            ksort($mine);
            $overrides[$group] = $mine;
        }

        $where = ['TYPE' => TableLayouts::TYPE, 'USERNAME' => '', 'TABLENAME' => self::SETTING];
        DB::table(self::SETTINGS_TABLE)->where(['TYPE' => TableLayouts::TYPE, 'TABLENAME' => self::SETTING])
            ->where(fn ($q) => $q->whereNull('USERNAME')->orWhere('USERNAME', ''))->delete();
        if ($overrides !== []) {
            DB::table(self::SETTINGS_TABLE)->insert($where + ['NAME' => 'permissions', 'SEARCH' => json_encode($overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
        self::$overrides = $overrides;

        return $changed;
    }

    /** Letters in PHPRunner's order, each once: "sae" → "AES". */
    public static function clean(string $mask): string
    {
        $mask = strtoupper($mask);

        return implode('', array_filter(str_split(self::LETTERS), fn (string $l): bool => str_contains($mask, $l)));
    }

    public static function flush(): void
    {
        self::$overrides = null;
    }
}
