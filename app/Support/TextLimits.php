<?php

namespace App\Support;

/**
 * How many characters the Transfers list shows of its long text columns, per user (the rest in
 * the tooltip). Set on the list with «Μήκος κειμένου»; 0 = the whole text, on several lines.
 * Saved in the settings table (UserSetting, key `myat.transfers.text`: {column: chars}).
 */
class TextLimits
{
    public const SETTING = 'myat.transfers.text';

    public const MAX = 500;

    /** Column => [label, default characters]. */
    public const COLUMNS = [
        'From' => ['From', 25],
        'To' => ['To', 25],
        'Notes' => ['Transfer Notes', 30],
        'DriverNotes' => ['Driver Notes', 25],
        'PassengerName' => ['Passenger List', 25],
        'Flight_Ship_Num_From' => ['Flight / Ship', 20],
        'LeadName' => ['Lead Name', 20],
        'LesseeName' => ['Lessee Name', 20],
        'Assistant' => ['Assistant', 20],
        'FLNM' => ['FLNM', 20],
    ];

    /** @return array<string, int> the user's limits, defaults filled in */
    public static function all(): array
    {
        $saved = once(fn (): array => (array) UserSetting::get(self::SETTING, []));
        $limits = [];
        foreach (self::COLUMNS as $column => [, $default]) {
            $value = $saved[$column] ?? null;
            $limits[$column] = is_numeric($value) ? max(0, min(self::MAX, (int) $value)) : $default;
        }

        return $limits;
    }

    public static function for(string $column): int
    {
        return self::all()[$column] ?? 0;
    }

    /** Save the user's limits; values equal to the default are not stored. */
    public static function save(array $limits): void
    {
        $keep = [];
        foreach (self::COLUMNS as $column => [, $default]) {
            if (isset($limits[$column]) && is_numeric($limits[$column])) {
                $value = max(0, min(self::MAX, (int) $limits[$column]));
                if ($value !== $default) {
                    $keep[$column] = $value;
                }
            }
        }
        UserSetting::put(self::SETTING, $keep);
    }
}
