<?php

namespace App\Mcp;

use Illuminate\Support\Carbon;

/**
 * Ready questions (MCP prompts): in claude.ai they appear under «+» → the connector, and fill the
 * message with a question that uses the report tools. Greek, like the office. Each has an optional
 * argument or none; dates are worked out here so the question is concrete.
 */
class Prompts
{
    /** @return array<string, array{title: string, description: string, arguments: list<array>}> */
    public static function all(): array
    {
        return [
            'enimerosi-imeras' => [
                'title' => 'Ενημέρωση ημέρας',
                'description' => 'Τι έχουμε σήμερα (ή άλλη μέρα): σύνολα, κενά, κινδύνους, ανά όχημα.',
                'arguments' => [['name' => 'date', 'description' => 'Ημερομηνία YYYY-MM-DD (κενό = σήμερα)', 'required' => false]],
            ],
            'avrio' => [
                'title' => 'Προετοιμασία για αύριο',
                'description' => 'Τι πρέπει να κλείσει σήμερα για να πάει καλά η αυριανή μέρα.',
                'arguments' => [],
            ],
            'evdomada' => [
                'title' => 'Η εβδομάδα που έρχεται',
                'description' => 'Φόρτος ανά ημέρα για 7 ημέρες, χωρίς όχημα, tours χωρίς ξεναγό.',
                'arguments' => [],
            ],
            'minas' => [
                'title' => 'Ο μήνας με μια ματιά',
                'description' => 'Πωλήσεις, κέρδος, transfers του μήνα σε σύγκριση με πέρσι, με γράφημα.',
                'arguments' => [['name' => 'month', 'description' => 'Μήνας YYYY-MM (κενό = τρέχων)', 'required' => false]],
            ],
            'xronia' => [
                'title' => 'Η χρονιά μήνα-μήνα',
                'description' => 'Φέτος vs πέρσι ανά μήνα: πωλήσεις, κέρδος, transfers, με γράφημα και σχόλια.',
                'arguments' => [],
            ],
            'top-pelates' => [
                'title' => 'Κορυφαίοι πελάτες',
                'description' => 'Ποιοι πελάτες φέρνουν τις πωλήσεις και το κέρδος, και πώς άλλαξαν από πέρσι.',
                'arguments' => [['name' => 'period', 'description' => 'π.χ. «φέτος», «2025», «καλοκαίρι 2026» (κενό = φέτος)', 'required' => false]],
            ],
            'pelatis' => [
                'title' => 'Ένας πελάτης',
                'description' => 'Πλήρης εικόνα ενός πελάτη: πορεία, τύποι, ακυρώσεις, οφειλές, επόμενα.',
                'arguments' => [['name' => 'customer', 'description' => 'Όνομα πελάτη, π.χ. Viator', 'required' => true]],
            ],
            'parastatika' => [
                'title' => 'Παραστατικά και οφειλές',
                'description' => 'Τι μένει να τιμολογηθεί, ποιος μας χρωστά, τι χρωστάμε, με προτεραιότητες.',
                'arguments' => [],
            ],
            'stolos' => [
                'title' => 'Απόδοση στόλου',
                'description' => 'Πόσο δούλεψε κάθε όχημα, πόσα πήγαν σε συνεργάτες και τι κόστισαν.',
                'arguments' => [['name' => 'days', 'description' => 'Πόσες ημέρες πίσω (κενό = 30)', 'required' => false]],
            ],
            'rythmos' => [
                'title' => 'Ρυθμός κρατήσεων',
                'description' => 'Πόσα έχουμε κλείσει για τους επόμενους μήνες σε σύγκριση με το ίδιο σημείο πέρσι, και πόσο νωρίς κλείνει κάθε πελάτης.',
                'arguments' => [['name' => 'months', 'description' => 'Πόσοι μήνες μπροστά (κενό = 6)', 'required' => false]],
            ],
            'elegxos' => [
                'title' => 'Έλεγχος δεδομένων',
                'description' => 'Τι μοιάζει λάθος: χωρίς τιμή, TBD ώρες, πιθανά διπλά, επιβάτες πάνω από τις θέσεις, χωρίς οδηγό, ασυνήθιστα χαμηλές τιμές.',
                'arguments' => [],
            ],
            'akyroseis' => [
                'title' => 'Ακυρώσεις',
                'description' => 'Πόσες ακυρώσεις, από ποιους πελάτες και τι τύπους, φέτος vs πέρσι.',
                'arguments' => [],
            ],
        ];
    }

    /** @return list<array> for prompts/list */
    public static function definitions(): array
    {
        $list = [];
        foreach (self::all() as $name => $p) {
            $list[] = ['name' => $name, 'title' => $p['title'], 'description' => $p['description'], 'arguments' => $p['arguments']];
        }

        return $list;
    }

    /** @return array{description: string, messages: list<array>}|null */
    public static function get(string $name, array $args): ?array
    {
        $prompt = self::all()[$name] ?? null;
        if (! $prompt) {
            return null;
        }
        $today = Carbon::today();
        $arg = fn (string $key): string => trim((string) ($args[$key] ?? ''));
        $style = ' Απάντησε στα ελληνικά, σύντομα και πρακτικά: πρώτα τα 3–5 πιο σημαντικά ευρήματα, μετά οι λεπτομέρειες. Για κάθε transfer δώσε το #id ως σύνδεσμο (πεδίο link).';

        $text = match ($name) {
            'enimerosi-imeras' => 'Κάνε μου ενημέρωση για τη μέρα '.($arg('date') ?: $today->toDateString()).' με το εργαλείο day_briefing. '
                .'Θέλω: σύνολα (transfers, επιβάτες, πωλήσεις, ανά τύπο), τι χρειάζεται προσοχή (χωρίς όχημα, Pending, tours χωρίς ξεναγό, ανοιχτά θέματα) με τις ώρες, '
                .'και ένα σύντομο πρόγραμμα ανά όχημα (πρώτη/τελευταία ώρα, πόσες δουλειές, οδηγός).',
            'avrio' => 'Αύριο είναι '.$today->copy()->addDay()->toDateString().'. Με το day_briefing για αύριο, φτιάξε μου λίστα ενεργειών για σήμερα: '
                .'ποια transfers θέλουν όχημα (με ώρα και διαδρομή), ποια tours θέλουν ξεναγό, ποια είναι ακόμα Pending, ποια έχουν ανοιχτά θέματα, '
                .'και αν κάποιο όχημα έχει δουλειές πολύ κοντά τη μία στην άλλη.',
            'evdomada' => 'Δείξε μου την εβδομάδα '.$today->toDateString().' έως '.$today->copy()->addDays(6)->toDateString().': '
                .'με το kpis (group_by day, compare last_year) τον φόρτο ανά ημέρα σε γράφημα, και με το unassigned όσα δεν έχουν όχημα ανά ημέρα. '
                .'Ποια μέρα είναι η πιο βαριά και τι πρέπει να κλείσουμε πρώτα;',
            'minas' => self::month($arg('month'), $today),
            'xronia' => 'Σύγκρινε το '.$today->year.' με το '.($today->year - 1).' μήνα-μήνα: kpis από '.$today->copy()->startOfYear()->toDateString().' έως '.$today->toDateString()
                .' με group_by month και compare last_year, και το ίδιο για πέρσι. Κάνε γράφημα με πωλήσεις και κέρδος ανά μήνα για τις δύο χρονιές, '
                .'πες μου πού είμαστε πάνω και πού κάτω και γιατί (τύποι, πελάτες).',
            'top-pelates' => 'Ποιοι είναι οι κορυφαίοι πελάτες '.($arg('period') ?: 'φέτος ('.$today->year.')').'; '
                .'Με το kpis (group_by customer, compare last_year) δείξε τους 10 πρώτους με πωλήσεις, κέρδος, transfers, μέση τιμή και αλλαγή από πέρσι, '
                .'σε πίνακα και γράφημα. Ποιοι μεγαλώνουν, ποιοι πέφτουν;',
            'pelatis' => 'Δώσε μου την πλήρη εικόνα του πελάτη «'.$arg('customer').'» με το customer_report: πορεία ανά μήνα (γράφημα), τύποι, ακυρώσεις, '
                .'πόσα μας χρωστά, τι μένει να τιμολογηθεί, τα επόμενα transfers. Κλείσε με 2–3 παρατηρήσεις.',
            'parastatika' => 'Με το to_invoice: τι μένει να εκδοθεί (αποδείξεις/τιμολόγια) ανά πελάτη, με το παλαιότερο πρώτο, ποιοι μας χρωστούν τα περισσότερα '
                .'και τι χρωστάμε σε συνεργάτες. Δώσε μου λίστα προτεραιότητας για σήμερα.',
            'stolos' => 'Πώς δούλεψε ο στόλος τις τελευταίες '.((int) $arg('days') ?: 30).' ημέρες ('.$today->copy()->subDays(((int) $arg('days') ?: 30) - 1)->toDateString().' έως '.$today->toDateString().'); '
                .'Με το fleet_usage: ανά όχημα δουλειές, επιβάτες, πωλήσεις, ημέρες σε χρήση και οδηγοί, και πόσα πήγαν σε συνεργάτες με τι κόστος. '
                .'Ποιο όχημα υποαπασχολείται και πού θα μπορούσαμε να κρατήσουμε δουλειές αντί να τις δίνουμε έξω;',
            'rythmos' => 'Πώς γεμίζουν οι επόμενοι '.((int) $arg('months') ?: 6).' μήνες; Με το booking_pace: ανά μήνα τι έχουμε κλείσει (transfers και πωλήσεις) σε σύγκριση με το ίδιο σημείο πέρσι και τι ποσοστό του περσινού τελικού έχουμε ήδη. '
                .'Γράφημα με κλεισμένα φέτος, ίδιο σημείο πέρσι και περσινό τελικό ανά μήνα. Μετά: πόσες μέρες νωρίτερα κλείνει κάθε μεγάλος πελάτης και ποιοι κλείνουν της τελευταίας στιγμής. '
                .'Κλείσε με το συμπέρασμα: η σεζόν πάει μπροστά ή πίσω, και πού να προσέξουμε.',
            'elegxos' => 'Τρέξε το data_checks και δώσε μου λίστα με ό,τι μοιάζει λάθος, ανά έλεγχο: πόσα και ποια (#id με σύνδεσμο, ημέρα, πελάτης, τι ακριβώς). '
                .'Πρώτα τα επείγοντα (σήμερα/αύριο: χωρίς ώρα, χωρίς οδηγό, επιβάτες πάνω από τις θέσεις), μετά τα οικονομικά (χωρίς τιμή, ασυνήθιστα χαμηλή τιμή), μετά τα πιθανά διπλά. '
                .'Αν ένας έλεγχος είναι καθαρός, πες το σε μία γραμμή.',
            'akyroseis' => 'Ανάλυσε τις ακυρώσεις του '.$today->year.' σε σύγκριση με το '.($today->year - 1).' (ίδιο διάστημα έως σήμερα) με run_sql στο transfers (Status = \'Cancelled\'): '
                .'ανά μήνα, ανά πελάτη (counterparties.CounterShortName μέσω cID_Customer) και ανά τύπο, και ως ποσοστό των κρατήσεων. Γράφημα ανά μήνα.',
        };

        return ['description' => $prompt['description'], 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text.$style]]]];
    }

    private static function month(string $value, Carbon $today): string
    {
        $month = preg_match('/^\d{4}-\d{2}$/', $value) ? Carbon::createFromFormat('!Y-m', $value) : $today->copy()->startOfMonth();
        $end = $month->isSameMonth($today) ? $today : $month->copy()->endOfMonth();

        return 'Πώς πάει ο μήνας '.$month->locale('el')->translatedFormat('F Y').'; Με το kpis από '.$month->toDateString().' έως '.$end->toDateString()
            .' (compare last_year, group_by day) και με group_by type και customer: πωλήσεις, κέρδος, transfers, επιβάτες σε σύγκριση με πέρσι, '
            .'γράφημα ανά ημέρα, και τι εξηγεί τη διαφορά.';
    }
}
