<?php

namespace App\Support;

use App\Models\Transfer;
use Illuminate\Support\Carbon;

/**
 * PHPRunner's BeforeAdd / BeforeEdit date rules for transfers, with the same messages.
 * Used by the edit form and by editing in the list.
 */
class TransferRules
{
    public static function transferDateError(mixed $value, ?Transfer $record, mixed $importDate, bool $creating): ?string
    {
        if (blank($value)) {
            return null;
        }

        $date = Carbon::parse($value)->startOfDay();
        $import = filled($importDate) ? Carbon::parse($importDate)->startOfDay() : null;

        if ($creating) {
            if ($date->lte(Carbon::today()->subDays(7))) {
                return 'Η ημερομηνία δεν μπορεί να είναι παλαιότερη των 7 ημερών';
            }

            return ($import && $date->lt($import)) ? 'Transfer Date cannot be before Date in date' : null;
        }

        // Only a changed date is checked, so old transfers stay editable.
        if (($record?->TransferDate && $record->TransferDate->isSameDay($date)) || $date->year < 2000) {
            return null;
        }

        if ($date->lte(Carbon::yesterday())) {
            return 'Η ημερομηνία δεν μπορεί να είναι παλαιότερη της σημερινής';
        }

        return ($import && $date->lt($import)) ? 'Transfer Date cannot be before Date in date' : null;
    }

    /**
     * A typed time as HH:MM, or null when it is not a time. Accepts 13:05, 1:05, 1.05, 13 05,
     * 1305, 105 (= 01:05), 13 and 1 (= 13:00, 01:00). Blank stays ''.
     */
    public static function clockTime(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        if (preg_match('/^(\d{1,2})[:.\s](\d{2})(?::\d{2})?$/', $value, $m)) {
            [$hours, $minutes] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^\d{1,4}$/', $value)) {
            [$hours, $minutes] = strlen($value) <= 2
                ? [(int) $value, 0]
                : [(int) substr($value, 0, -2), (int) substr($value, -2)];
        } else {
            return null;
        }

        return $hours < 24 && $minutes < 60 ? sprintf('%02d:%02d', $hours, $minutes) : null;
    }
}
