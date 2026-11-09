<?php

namespace Database\Seeders;

use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Services\RecordService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

/**
 * Demo data for the parts of the dashboard a seeded clinic leaves empty, and
 * for the two reports its last two cards now open:
 *
 *  - reminders falling due over the days ahead, so the notifications list has
 *    rows in all three badges (today, within two days, later) and the two
 *    «tell the owners» buttons have somebody to write to;
 *  - this month's controlled-drug movements — a delivery and two visits that
 *    used one — so the register the Ελεγχόμενα φάρμακα card opens is not an
 *    empty month;
 *  - the clinic's own books: the price list, a bill on every visit and on the
 *    appointments that never became one, the rent, wages, bills and taxes of
 *    the last twelve months, what the deliveries cost, and the payments —
 *    most settled, some part paid, a few left owed so the debtors report has
 *    its ageing.
 *
 *   php artisan db:seed --class=DemoDashboardSeeder
 *
 * Dates are counted from today, so it fills today's dashboard whenever it is
 * run. Everything goes through RecordService, as in the app, so the reminders'
 * occurrences are generated, the uses move the stock and every charge, cost
 * and payment works the books out by itself. Each of the three parts is
 * skipped if it has been run already, so running it twice adds nothing.
 *
 * It expects a clinic that is already seeded (owners, patients, visits) with
 * its materials (DemoStockSeeder); run those first.
 */
class DemoDashboardSeeder extends Seeder
{
    /** Reminders coming due: [days from today, title, every days/months/years, times]. */
    private const DUE = [
        [0, 'Εμβόλιο λύσσας', [0, 0, 1], null],
        [1, 'Αντιπαρασιτικό spot-on', [0, 3, 0], 4],
        [2, 'Επανέλεγχος μετά τη θεραπεία', [0, 0, 0], null],
        [3, 'Εμβόλιο DHPPi', [0, 0, 1], null],
        [4, 'Αποπαρασίτωση', [0, 1, 0], 6],
        [6, 'Έλεγχος δοντιών', [0, 6, 0], 3],
        [7, 'Εμβόλιο γάτας RCP', [0, 0, 1], null],
    ];

    /** The price list: [name, price with the VAT in it, VAT rate]. */
    private const SERVICES = [
        ['Κλινική εξέταση', '30.00', 24],
        ['Εμβολιασμός', '25.00', 24],
        ['Αποπαρασίτωση', '15.00', 24],
        ['Αιματολογικός έλεγχος', '45.00', 24],
        ['Ακτινογραφία', '55.00', 24],
        ['Υπέρηχος κοιλίας', '60.00', 24],
        ['Καθαρισμός δοντιών', '90.00', 24],
        ['Στείρωση γάτας', '120.00', 24],
        ['Στείρωση σκύλου', '180.00', 24],
        ['Τοποθέτηση microchip', '35.00', 24],
        ['Νοσηλεία ημέρας', '40.00', 24],
        ['Μικρή χειρουργική επέμβαση', '150.00', 24],
    ];

    /** What a visit is billed, by its turn in the list (indexes into SERVICES). */
    private const BILLS = [
        [0], [0, 1], [0, 3], [6, 0], [7, 0], [0, 2],
        [4, 0], [0, 1, 2], [5, 0], [10, 0], [11, 0], [0, 9],
    ];

    /** What an appointment that never became a visit is billed. */
    private const APPOINTMENT_BILLS = [[1], [2], [0], [9], [0, 1]];

    /**
     * The clinic's own, every month: [day, category, description, amount, VAT
     * inside it?]. Sized to the practice the demo records describe — one vet
     * with a part-time assistant and thirty animals on the books — so that
     * the report reads as a small clinic a little in profit and not as one
     * paying a hospital's wages out of thirty patients.
     */
    private const MONTHLY = [
        [5, 'rent', 'Ενοίκιο ιατρείου', '420.00', false],
        [18, 'utilities', 'ΔΕΗ, νερό και τηλέφωνο', '110.00', true],
        [28, 'salaries', 'Μισθοδοσία βοηθού (μερική απασχόληση)', '300.00', false],
    ];

    /** And once in a while: months back => [day, category, description, amount, VAT inside it?]. */
    private const NOW_AND_THEN = [
        10 => [12, 'equipment', 'Ψηφιακός ακτινολογικός αισθητήρας', '910.00', true],
        9 => [20, 'tax', 'ΦΠΑ τριμήνου', '180.00', false],
        6 => [20, 'tax', 'ΦΠΑ τριμήνου', '195.00', false],
        4 => [8, 'equipment', 'Ψυγείο εμβολίων', '260.00', true],
        3 => [20, 'tax', 'ΦΠΑ τριμήνου', '175.00', false],
        1 => [14, 'expense_other', 'Συνδρομή λογισμικού και ασφάλιστρα', '140.00', true],
    ];

    /**
     * What the clinic sold over the counter each month — food and flea
     * treatments, the income a practice has that is nobody's visit. Without it
     * the books would be the bills of thirty animals against a year of rent.
     */
    private const SHOP = [22, 'products', 'Πωλήσεις τροφών και αντιπαρασιτικών'];

    /** What a delivery cost, per material: a lot's cost is this times what came in. */
    private const UNIT_COST = [
        'vaccine' => '4.80', 'controlled' => '9.50', 'medicine' => '2.40',
        'consumable' => '0.60', 'food' => '1.90', 'other' => '1.00',
    ];

    /** This month's controlled drugs: a delivery and the two visits that used one. */
    private const CONTROLLED_LOT = 'KT9043';

    public function run(RecordService $records): void
    {
        $clinic = User::query()->orderBy('id')->firstOrFail();
        // In the clinic's own language, not the command line's. The books write
        // their own lines through __() and **store** them — «Επίσκεψη 2026-11-03
        // — Λούνα» (App\Services\LedgerService) — and a run left at the app's
        // default locale would leave English words in a Greek clinic's entries:
        // they are the fallback a record tidied away leaves behind.
        if (in_array((string) $clinic->locale, SetLocale::LOCALES, true)) {
            App::setLocale((string) $clinic->locale);
        }
        Tenant::act((int) $clinic->id, fn () => $this->seed($records));
    }

    private function seed(RecordService $records): void
    {
        $this->reminders($records);
        $this->controlled($records);
        $this->books($records);
    }

    /* ------------------------------------------------ the days ahead */

    /**
     * Reminders falling due from today on, each for a pet whose owner can be
     * written to, so the notifications list and the two «tell the owners»
     * buttons both have something in them.
     */
    private function reminders(RecordService $records): void
    {
        $today = CarbonImmutable::today();
        $due = Tenant::table('notifications')
            ->whereBetween('due_date', [$today->toDateString(), $today->addDays(7)->toDateString()])->count();
        if ($due > 0) {
            $this->command->warn("$due reminders are already due in the next 7 days: none added.");

            return;
        }
        $patients = $this->reachablePatients(count(self::DUE));
        $vets = Tenant::table('veterinarians')->orderBy('veterinarian_id')->pluck('veterinarian_id')->all();
        if (! $patients) {
            $this->command->warn('No patient with an owner we could write to: no reminders added.');

            return;
        }
        foreach (self::DUE as $i => [$days, $title, [$d, $m, $y], $times]) {
            $records->create('reminders', [
                'patient_id' => $patients[$i % count($patients)],
                'veterinarian_id' => $vets ? $vets[$i % count($vets)] : null,
                'title' => $title,
                'start_date' => $today->addDays($days)->toDateString(),
                'every_days' => $d, 'every_months' => $m, 'every_years' => $y,
                'occurrences' => $times,
            ]);
        }
        $this->command->info(count(self::DUE).' reminders added, falling due over the next week.');
    }

    /**
     * Pets whose owner has an email or a mobile number — the dashboard's two
     * buttons only ever count the owners a message could reach.
     *
     * @return string[]
     */
    private function reachablePatients(int $limit): array
    {
        return Tenant::table('patients as p')
            ->join('owners as o', fn (JoinClause $j) => Tenant::on($j, 'o.owner_id', 'p.owner_id'))
            ->where(fn ($w) => $w->whereNotNull('o.email')->orWhereNotNull('o.phone'))
            ->orderBy('p.patient_id')->limit($limit)->pluck('p.patient_id')->all();
    }

    /* ------------------------------------------- the controlled drugs */

    /**
     * A controlled delivery and two visits that used one, inside this month —
     * the register opens on the month it is read in, and these drugs are the
     * one thing on the dashboard a clinic is answerable for by law.
     */
    private function controlled(RecordService $records): void
    {
        $today = CarbonImmutable::today();
        $drug = Tenant::table('products')->where('category', 'controlled')->orderBy('product_id')->first();
        if (! $drug) {
            $this->command->warn('No controlled material: run DemoStockSeeder first.');

            return;
        }
        if (Tenant::table('stock_batches')->where('lot_number', self::CONTROLLED_LOT)->exists()) {
            $this->command->warn('This month\'s controlled delivery is already there: nothing added.');

            return;
        }
        $lot = $records->create('stock_batches', [
            'product_id' => $drug->product_id, 'lot_number' => self::CONTROLLED_LOT,
            'received_date' => $today->subDays(3)->toDateString(), 'expiry_date' => $today->addYears(2)->toDateString(),
            'received_quantity' => 20, 'total_cost' => '190.00',
        ])['id'];

        // Two visits of the last few days, so the register has uses as well as
        // receipts: the month is four days old when this runs at its start.
        $patients = $this->reachablePatients(2);
        $visits = [
            [1, 'Χωλότητα πίσω αριστερά', 'Ρήξη πρόσθιου χιαστού', 'Χειρουργική αποκατάσταση υπό γενική αναισθησία', 2],
            [3, 'Σπασμένος κυνόδοντας', 'Κάταγμα δοντιού', 'Εξαγωγή δοντιού υπό γενική αναισθησία', 1],
        ];
        $made = 0;
        foreach ($visits as $i => [$days, $complaint, $diagnosis, $treatment, $quantity]) {
            if (! isset($patients[$i])) {
                continue;
            }
            $visit = $records->create('clinical_history', [
                'patient_id' => $patients[$i], 'visit_date' => $today->subDays($days)->toDateString(),
                'complaint' => $complaint, 'diagnosis' => $diagnosis, 'treatment' => $treatment,
            ])['id'];
            $records->create('stock_usage', ['record_id' => $visit, 'product_id' => $drug->product_id,
                'batch_id' => $lot, 'quantity' => $quantity]);
            $made++;
        }
        $this->command->info("A controlled delivery and $made visits that used it added, inside this month.");
    }

    /* ----------------------------------------------------- the books */

    private function books(RecordService $records): void
    {
        $services = $this->priceList($records);
        $bills = $this->bills($records, $services);
        $sales = $this->shopSales($records);
        $expenses = $this->ownCosts($records) + $this->deliveryCosts($records);
        $this->payments($records);
        $this->command->info("$bills bills, $sales months of counter sales and $expenses of the clinic's own costs added to the books.");
    }

    /**
     * The price list, which every bill is made of.
     *
     * @return string[] service ids, in the order of SERVICES
     */
    private function priceList(RecordService $records): array
    {
        $have = Tenant::table('services')->pluck('service_id', 'name')->all();
        $ids = [];
        foreach (self::SERVICES as [$name, $price, $vat]) {
            $ids[] = $have[$name] ?? $records->create('services',
                ['name' => $name, 'price' => $price, 'vat_rate' => $vat])['id'];
        }

        return $ids;
    }

    /**
     * A bill on every visit, and on the past appointments that never became
     * one — each becoming a single income entry owed by the animal's owner,
     * which is the books filling themselves in (App\Listeners\AdjustLedger).
     *
     * @param  string[]  $services
     */
    private function bills(RecordService $records, array $services): int
    {
        $billed = 0;
        $visits = Tenant::table('clinical_history')->orderBy('visit_date')->pluck('record_id')->all();
        foreach ($visits as $i => $visit) {
            if (Tenant::table('charges')->where('record_id', $visit)->exists()) {
                continue;
            }
            foreach (self::BILLS[$i % count(self::BILLS)] as $line) {
                $records->create('charges', ['record_id' => $visit, ...$this->line($services, $line)]);
            }
            $billed++;
        }
        // Appointments whose own card is where a nail clip or a vaccination is
        // billed: the pet never had a visit written for it.
        $appointments = Tenant::table('appointments as a')
            ->where('a.start_time', '<', CarbonImmutable::today()->toDateString())
            ->whereNotExists(fn ($q) => $q->select('*')->from('clinical_history as h')
                ->whereColumn('h.user_id', 'a.user_id')->whereColumn('h.appointment_id', 'a.appointment_id'))
            ->orderBy('a.start_time')->pluck('a.appointment_id')->all();
        foreach ($appointments as $i => $appointment) {
            if ($i % 2 || Tenant::table('charges')->where('appointment_id', $appointment)->exists()) {
                continue; // every other one, and never one already billed
            }
            foreach (self::APPOINTMENT_BILLS[$i % count(self::APPOINTMENT_BILLS)] as $line) {
                $records->create('charges', ['appointment_id' => $appointment, ...$this->line($services, $line)]);
            }
            $billed++;
        }

        return $billed;
    }

    /**
     * One line of a bill, out of the price list: the service fills in what it
     * is called, what it costs and the VAT inside that, as the form does.
     *
     * @param  string[]  $services
     * @return array<string, string|int>
     */
    private function line(array $services, int $i): array
    {
        [$name, $price, $vat] = self::SERVICES[$i];

        return ['service_id' => $services[$i], 'description' => $name, 'quantity' => 1,
            'price' => $price, 'vat_rate' => $vat];
    }

    /** A month of counter sales for each of the last twelve, each a little different. */
    private function shopSales(RecordService $records): int
    {
        [$day, $category, $description] = self::SHOP;
        $made = 0;
        $month = CarbonImmutable::today()->startOfMonth();
        foreach (range(11, 0) as $back) {
            $date = $month->subMonths($back)->addDays($day - 1);
            if ($date->isFuture() || Tenant::table('ledger_entries')
                ->where('entry_date', $date->toDateString())->where('description', $description)->exists()) {
                continue;
            }
            // €700 to €1,080, by the month itself: a figure that moves, from nothing
            // random, and enough of one that the year closes a little in profit.
            $amount = number_format(700 + ($back * 137) % 400, 2, '.', '');
            // Nothing is said of the paid amount or the status: they are the books'
            // own (the Registry's `readonly`), written as owed and moved by a payment.
            $records->create('ledger_entries', ['kind' => 'income', 'entry_date' => $date->toDateString(),
                'category' => $category, 'description' => $description, 'amount' => $amount,
                'vat_amount' => $this->vatInside($amount, 24)]);
            $made++;
        }

        return $made;
    }

    /** The rent, the wages, the bills and the taxes of the last twelve months. */
    private function ownCosts(RecordService $records): int
    {
        $made = 0;
        $month = CarbonImmutable::today()->startOfMonth();
        foreach (range(11, 0) as $back) {
            $on = $month->subMonths($back);
            $rows = self::MONTHLY;
            if (isset(self::NOW_AND_THEN[$back])) {
                $rows[] = self::NOW_AND_THEN[$back];
            }
            foreach ($rows as [$day, $category, $description, $amount, $hasVat]) {
                $date = $on->addDays(min($day, $on->daysInMonth) - 1);
                if ($date->isFuture() || Tenant::table('ledger_entries')
                    ->where('entry_date', $date->toDateString())->where('description', $description)->exists()) {
                    continue; // a month that hasn't happened yet, or a cost already entered
                }
                $records->create('ledger_entries', ['kind' => 'expense', 'entry_date' => $date->toDateString(),
                    'category' => $category, 'description' => $description, 'amount' => $amount,
                    // NOT NULL in the database and an empty field is a NULL: a cost with
                    // no VAT on its invoice has none. The paid amount and the status are
                    // the books' own, as above.
                    'vat_amount' => $hasVat ? $this->vatInside($amount, 24) : '0.00']);
                $made++;
            }
        }

        return $made;
    }

    /**
     * What the deliveries cost: a batch's own cost is one expense dated by the
     * receipt, which the books do themselves — so this only fills in the cost
     * of the lots that came in without one.
     */
    private function deliveryCosts(RecordService $records): int
    {
        $lots = Tenant::table('stock_batches as b')
            ->join('products as p', fn (JoinClause $j) => Tenant::on($j, 'p.product_id', 'b.product_id'))
            ->whereNull('b.total_cost')
            ->orderBy('b.batch_id')
            ->get(['b.*', 'p.category']);
        foreach ($lots as $lot) {
            $row = (array) $lot;
            $cost = (float) (self::UNIT_COST[$row['category']] ?? self::UNIT_COST['other']) * (int) $row['received_quantity'];
            // The whole row back, as a saved form sends it: an update validates
            // what it is given, so a required field left out reads as missing.
            $records->update('stock_batches', $row['batch_id'],
                [...$row, 'total_cost' => number_format($cost, 2, '.', '')]);
        }

        return $lots->count();
    }

    /**
     * What has been paid: most bills settled on the day, a few part paid and a
     * few left owed (the debtors report's own ageing), and the clinic's own
     * costs paid in full by bank transfer.
     */
    private function payments(RecordService $records): void
    {
        $methods = ['cash', 'card', 'bank'];
        $entries = Tenant::table('ledger_entries')->whereNotExists(
            fn ($q) => $q->select('*')->from('payments as k')
                ->whereColumn('k.user_id', 'ledger_entries.user_id')->whereColumn('k.entry_id', 'ledger_entries.entry_id')
        )->where('paid_amount', 0)->orderBy('entry_date')
            ->get(['entry_id', 'kind', 'entry_date', 'amount', 'record_id', 'appointment_id']);
        $paid = 0;
        foreach ($entries as $i => $entry) {
            $amount = (float) $entry->amount;
            if ($amount <= 0) {
                continue;
            }
            if ($entry->kind === 'expense') {
                $records->create('payments', ['entry_id' => $entry->entry_id, 'paid_on' => $entry->entry_date,
                    'amount' => number_format($amount, 2, '.', ''), 'method' => 'bank']);
                $paid++;

                continue;
            }
            // A bill an owner takes away is the only one that can be owed: what
            // was sold over the counter was paid at the counter.
            $billed = $entry->record_id !== null || $entry->appointment_id !== null;
            if ($billed && $i % 7 === 0) {
                continue; // left owed
            }
            $part = $billed && $i % 5 === 0;
            $records->create('payments', ['entry_id' => $entry->entry_id, 'paid_on' => $entry->entry_date,
                'amount' => number_format($part ? round($amount * 0.4, 2) : $amount, 2, '.', ''),
                'method' => $methods[$i % 3]]);
            $paid++;
        }
        $this->command->info("$paid payments recorded.");
    }

    /** The VAT already inside an amount, rounded as a printed line is. */
    private function vatInside(string $amount, int $rate): string
    {
        return number_format(round((float) $amount * $rate / (100 + $rate), 2), 2, '.', '');
    }
}
