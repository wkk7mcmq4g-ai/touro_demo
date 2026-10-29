<?php

namespace App\Support;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Help;
use App\Filament\Pages\TodayJobs;
use App\Filament\Resources\Transfers\TransferResource;
use Illuminate\Support\Facades\Route;

/**
 * Περιήγηση: short guided tours of the main screens. Each step points at a part of the screen
 * (CSS selectors, the first visible one wins; none = a note in the middle) with a title and a line
 * of text. Steps whose part isn't on the screen (rights, phone layout) are skipped in the browser.
 *
 * A screen's tour starts by itself the first time the user opens it, unless they turned the tours
 * off ("Να μην εμφανιστεί ξανά" or the switch in Βοήθεια). Βοήθεια → Περιήγηση starts any tour again
 * (?tour=<key> on the screen's address). Per-user state in the settings table (UserSetting, key
 * `myat.tour`): {"off": bool, "seen": [keys]}. View: filament/tour/runner.
 */
class Walkthrough
{
    public const SETTING = 'myat.tour';

    /**
     * @return array<string, array{title: string, intro: string, route: string, url: callable, can: callable, steps: list<array{el: ?string, title: string, text: string}>}>
     */
    public static function tours(): array
    {
        $name = (string) config('business.name');

        return [
            'welcome' => [
                'title' => 'Γνωριμία με την εφαρμογή',
                'intro' => 'Μενού, αναζήτηση, βοήθεια και Dashboard.',
                'route' => 'filament.admin.pages.dashboard',
                'url' => fn (): string => Dashboard::getUrl(),
                'can' => fn (): bool => true,
                'steps' => [
                    ['el' => null, 'title' => 'Καλώς ήρθατε στο '.$name, 'text' => 'Μια σύντομη περιήγηση στα βασικά, λιγότερο από ένα λεπτό. Μπορείτε να την κλείσετε όποτε θέλετε και να την ξαναδείτε από τη Βοήθεια.'],
                    ['el' => '.fi-sidebar-nav', 'title' => 'Το μενού', 'text' => 'Όλες οι οθόνες, σε ομάδες. Με «Το μενού μου» βάζετε αγαπημένα, αλλάζετε σειρά και κρύβετε ό,τι δεν χρησιμοποιείτε.'],
                    ['el' => '.fi-layout-sidebar-toggle-btn, .fi-sidebar-open-collapse-sidebar-btn', 'title' => 'Το μενού', 'text' => 'Στο κινητό το μενού ανοίγει από εδώ: όλες οι οθόνες, η γρήγορη αναζήτηση, η Βοήθεια και ο λογαριασμός σας.'],
                    ['el' => '.fi-global-search-field', 'title' => 'Γρήγορη αναζήτηση', 'text' => 'Αριθμός transfer, όνομα, τηλέφωνο ή κωδικός κράτησης. Ανοίγει από οποιαδήποτε οθόνη με Ctrl K (στο Mac ⌘K).'],
                    ['el' => '.myat-kpis', 'title' => 'Η εικόνα της ημέρας', 'text' => 'Σήμερα, αύριο, εκκρεμότητες. Πατήστε ένα πλακίδιο για να ανοίξει η λίστα του.'],
                    ['el' => '.myat-attention', 'title' => 'Χρειάζονται προσοχή', 'text' => 'Ό,τι θέλει κίνηση. Στα «Χωρίς όχημα» ανοίγει η λίστα και δίνετε όχημα επιτόπου με το κουμπί «Όχημα».'],
                    ['el' => '.myat-help-btn', 'title' => 'Βοήθεια', 'text' => 'Σε κάθε οθόνη: ανοίγει δίπλα το κομμάτι του εγχειριδίου που την αφορά.'],
                    ['el' => '.fi-user-menu-trigger', 'title' => 'Ο λογαριασμός σας', 'text' => 'Το μενού μου, Βοήθεια (εκεί είναι και οι περιηγήσεις), αποσύνδεση και η έκδοση της εφαρμογής.'],
                ],
            ],
            'transfers' => [
                'title' => 'Transfers: η λίστα',
                'intro' => 'Καρτέλες, προβολές, αλλαγές με διπλό κλικ και μαζικά.',
                'route' => 'filament.admin.resources.transfers.index',
                'url' => fn (): string => TransferResource::getUrl('index'),
                'can' => fn (): bool => TransferResource::canViewAny(),
                'steps' => [
                    ['el' => '.fi-resource-transfers .fi-tabs', 'title' => 'Καρτέλες', 'text' => 'Σήμερα, αύριο, 5 ημέρες, εκκρεμότητες ή όλα. Ο αριθμός δείχνει πόσα έχει η καθεμία.'],
                    ['el' => '[data-tour=views]', 'title' => 'Προβολές', 'text' => 'Έτοιμες λίστες με ένα κλικ: αύριο αεροδρόμιο ή λιμάνι, χωρίς όχημα, tours χωρίς ξεναγό, on hold…'],
                    ['el' => '[data-tour=dates]', 'title' => 'Ημερομηνίες', 'text' => 'Γρήγορα διαστήματα, όπως στο PHPRunner: χθες, εβδομάδα, μήνας…'],
                    ['el' => '.fi-ta-search-field', 'title' => 'Αναζήτηση', 'text' => 'Σε όνομα, τηλέφωνο, διαδρομή, πτήση, σημειώσεις και οδηγό.'],
                    ['el' => '.myat-id-link', 'title' => 'Άνοιγμα transfer', 'text' => 'Πατήστε τον αριθμό (ή το μολύβι). Κλικ αλλού στη γραμμή δεν ανοίγει τίποτα.'],
                    ['el' => '.myat-dblclick-edit', 'title' => 'Διπλό κλικ για αλλαγή', 'text' => 'Coach, Status, ώρα, ξεναγός και Driver Notes αλλάζουν επιτόπου, χωρίς να ανοίξετε το transfer.'],
                    ['el' => '.fi-ta-record-checkbox', 'title' => 'Μαζικές αλλαγές', 'text' => 'Τικάρετε γραμμές και πατήστε «Αλλαγή»: ένα πεδίο, ίδια τιμή σε όλα. Εδώ είναι και η Τιμολόγηση.'],
                    ['el' => '.fi-ta-filters-trigger-action-ctn, .fi-ta-col-manager-trigger-action-ctn', 'title' => 'Φίλτρα και στήλες', 'text' => 'Φίλτρα, επιλογή και σειρά στηλών, αποθηκευμένα φίλτρα και Excel. Η διάταξη μένει για εσάς.'],
                ],
            ],
            'transfer-form' => [
                'title' => 'Transfers: η καρτέλα',
                'intro' => 'Ενότητες, αποθήκευση, επιστροφή.',
                'route' => 'filament.admin.resources.transfers.edit',
                'url' => fn (): ?string => ($id = TransferResource::getModel()::query()->latest('TransferID')->value('TransferID')) ? TransferResource::getUrl('edit', ['record' => $id]) : null,
                'can' => fn (): bool => TransferResource::canViewAny(),
                'steps' => [
                    ['el' => '.fi-sc-tabs-tab, .fi-tabs', 'title' => 'Ενότητες', 'text' => 'Στοιχεία, σημειώσεις, οικονομικά, products, αρχεία, σχόλια οδηγού. Ο αριθμός δείχνει πόσα υπάρχουν.'],
                    ['el' => '.fi-ac-btn-action[wire\\:click*=returnTrip], [wire\\:click*=returnTrip]', 'title' => 'Επιστροφή', 'text' => 'Σε Arrival ή Departure φτιάχνει το αντίστροφο δρομολόγιο: δίνετε μόνο ημερομηνία και ώρα.'],
                    ['el' => '.fi-sc-actions.fi-sticky .fi-ac, .fi-form-actions', 'title' => 'Αποθήκευση', 'text' => '«Αποθήκευση» (ή Ctrl S) και μένετε εδώ· «Αποθήκευση & πίσω» για τη λίστα, όπως την αφήσατε.'],
                ],
            ],
            'today' => [
                'title' => 'Σήμερα (κινητό)',
                'intro' => 'Τα δρομολόγια της ημέρας ως κάρτες, με κλήση και WhatsApp.',
                'route' => 'filament.admin.pages.today',
                'url' => fn (): string => TodayJobs::getUrl(),
                'can' => fn (): bool => TodayJobs::canAccess(),
                'steps' => [
                    ['el' => '.myat-today-bar', 'title' => 'Ημέρα', 'text' => 'Χθες, σήμερα, αύριο ή όποια μέρα θέλετε.'],
                    ['el' => '.myat-today-filter', 'title' => 'Φίλτρο και αναζήτηση', 'text' => 'Όλα ή μόνο όσα δεν έχουν όχημα· αναζήτηση σε όνομα, όχημα, οδηγό.'],
                    ['el' => '.myat-today-driver .myat-today-call', 'title' => 'Ο οδηγός', 'text' => 'Κλήση ή WhatsApp με ένα πάτημα. Το ίδιο και για τον επιβάτη πιο κάτω.'],
                    ['el' => '.myat-today-fix', 'title' => 'Χωρίς όχημα', 'text' => 'Δίνετε όχημα από εδώ, χωρίς να ανοίξετε το transfer.'],
                ],
            ],
        ];
    }

    /** @return array{off: bool, seen: list<string>} */
    public static function state(): array
    {
        $s = UserSetting::get(self::SETTING, []);

        return ['off' => (bool) ($s['off'] ?? false), 'seen' => array_values(array_filter((array) ($s['seen'] ?? []), 'is_string'))];
    }

    public static function markSeen(string $key): void
    {
        abort_unless(array_key_exists($key, self::tours()), 422);
        $s = self::state();
        $s['seen'] = array_values(array_unique([...$s['seen'], $key]));
        UserSetting::put(self::SETTING, $s);
    }

    /** Tours on (start by themselves on screens not seen yet) or off (only from Βοήθεια). */
    public static function setOff(bool $off): void
    {
        UserSetting::put(self::SETTING, ['off' => $off] + self::state());
    }

    /** The tours this user may take, for Βοήθεια → Περιήγηση. */
    public static function available(): array
    {
        $seen = self::state()['seen'];
        $list = [];
        foreach (self::tours() as $key => $tour) {
            if (($tour['can'])() && ($url = ($tour['url'])())) {
                $list[$key] = ['title' => $tour['title'], 'intro' => $tour['intro'], 'seen' => in_array($key, $seen, true),
                    'url' => $url.(str_contains($url, '?') ? '&' : '?').'tour='.$key];
            }
        }

        return $list;
    }

    /**
     * What the runner needs on this page: the tour for the current screen (if any), and whether it
     * starts by itself (first visit, tours on) or because ?tour= asked for it. Null = nothing to run.
     *
     * @return array{key: string, steps: list<array>, auto: bool, saveUrl: string, helpUrl: string}|null
     */
    public static function forRequest(): ?array
    {
        if (! auth()->check() || filament()->getCurrentPanel()?->getId() !== 'admin') {
            return null;
        }
        $route = Route::currentRouteName();
        foreach (self::tours() as $key => $tour) {
            if ($tour['route'] !== $route || ! ($tour['can'])()) {
                continue;
            }
            $asked = request()->query('tour') === $key;
            $state = self::state();
            $auto = ! $state['off'] && ! in_array($key, $state['seen'], true);
            if (! $asked && ! $auto) {
                return null;
            }

            return ['key' => $key, 'steps' => $tour['steps'], 'auto' => ! $asked, 'saveUrl' => route('tour.state'),
                'helpUrl' => Help::getUrl(['topic' => 'tours'])];
        }

        return null;
    }
}
