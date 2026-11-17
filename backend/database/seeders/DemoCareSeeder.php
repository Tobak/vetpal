<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\RecordService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Demo data for the five tables the other seeders leave empty [250]: the
 * cages, the ward and its sheet, a patient's medicines, the prescriptions
 * with what is on them, and the owners' appointment requests.
 *
 *   php artisan db:seed --class=DemoCareSeeder
 *
 * It is the half of a practice the demo clinic could not show: the dashboard
 * had its reminders and its books (DemoDashboardSeeder) and its materials
 * (DemoStockSeeder), while the calendar's ward week, a pet's medicines and
 * every prescription page stood empty — which is also what the how-to's
 * screenshots could not be taken of.
 *
 * Dates are counted from today, so what it writes is a ward with animals in
 * it **now** whenever it is run, with the sheet filled in for them. Everything
 * goes through RecordService, as in the app, so the prescriptions' `valid_until`
 * is worked out by the law's own rule (App\Listeners\StampValidity) and every
 * refusal a card would make is made here too.
 *
 * It **tops up** rather than refusing: each row is looked for by what makes it
 * itself — a cage by its name, a stay by its animal and its hour, a request by
 * its day — so running it twice adds nothing, and running it on a clinic that
 * already has two cages adds the other five. An animal already in hospital is
 * never given a second open stay (the table's own rule), so the ward's two
 * open stays go to animals that have none.
 *
 * It expects a clinic that is already seeded, with its patients, its vets and
 * its materials; run DemoStockSeeder and DemoDashboardSeeder first.
 */
class DemoCareSeeder extends Seeder
{
    /** The ward itself: [name, kind, notes]. */
    private const CAGES = [
        ['Κλουβί 1', 'cage', 'Μικρόσωμα, δίπλα στο γραφείο.'],
        ['Κλουβί 2', 'cage', null],
        ['Κλουβί 3', 'cage', null],
        ['Box 1', 'box', 'Για μεγαλόσωμους σκύλους.'],
        ['Θερμοκοιτίδα', 'incubator', 'Νεογνά και μικρόσωμα που δεν κρατούν θερμοκρασία.'],
        ['Οξυγονοθάλαμος', 'oxygen', null],
        ['Απομόνωση', 'isolation', 'Μεταδοτικά περιστατικά. Χωριστά γάντια και ποδιά.'],
    ];

    /**
     * The stays: [hours ago it came in, hours ago it left (null: still in),
     * status, reason, cage, days from today it is expected out, instructions].
     *
     * The two open ones are what the ward week is drawn for; the four that are
     * over are what its list and its colours are read by, and the last two are
     * the two endings a ward really has besides going home.
     */
    private const STAYS = [
        [54, null, 'in', 'Μετεγχειρητική παρακολούθηση', 'Κλουβί 2', 1,
            'Αναλγησία κάθε 8 ώρες. Έλεγχος τραύματος πρωί-βράδυ. Νηστεία ως το πρωί.'],
        [9, null, 'in', 'Δύσπνοια — παρακολούθηση σε οξυγόνο', 'Οξυγονοθάλαμος', 3,
            'Οξυγόνο 40%. SpO₂ ανά δίωρο. Ηρεμία, ελάχιστος χειρισμός.'],
        [10 * 24, 7 * 24, 'discharged', 'Γαστρεντερίτιδα — ενδοφλέβια υγρά', 'Κλουβί 1', null,
            'Ringer 2 ml/kg/h. Νηστεία 12 ώρες, μετά γαστρεντερική τροφή σε μικρές μερίδες.'],
        [21 * 24, 20 * 24, 'discharged', 'Στείρωση — παραμονή ημέρας', 'Κλουβί 3', null, null],
        [33 * 24, 32 * 24, 'referred', 'Κάταγμα μηριαίου — παραπομπή σε ορθοπεδικό', 'Box 1', null, null],
        [47 * 24, 46 * 24, 'died', 'Οξεία νεφρική ανεπάρκεια', 'Απομόνωση', null, null],
    ];

    /**
     * The sheet of the two animals that are in, by the hour: [stay (0 or 1),
     * hours ago, temp, pulse, respiration, SpO₂, food, what was given].
     *
     * Written as a ward writes it — a round in the morning, one in the
     * afternoon, one at night — so the folding sheet on the stay's card has
     * something to be read down, and the figures move the way a recovering
     * animal's do.
     */
    private const SHEET = [
        [0, 48, '39.4', 118, 32, 96, 'none', 'Μελοξικάμη 0,1 ml/kg SC'],
        [0, 38, '39.1', 112, 28, 97, 'little', 'Ορός Ringer 50 ml/h'],
        [0, 26, '38.8', 104, 26, 98, 'half', 'Αμοξικιλλίνη/κλαβουλανικό ½ δισκίο PO'],
        [0, 14, '38.6', 98, 24, 98, 'half', 'Μελοξικάμη 0,1 ml/kg SC'],
        [0, 3, '38.4', 96, 24, 99, 'all', 'Αμοξικιλλίνη/κλαβουλανικό ½ δισκίο PO'],
        [1, 7, '39.0', 168, 48, 91, 'none', 'Οξυγόνο 40%, φουροσεμίδη 2 mg/kg IV'],
        [1, 4, '38.7', 152, 40, 94, 'none', 'Οξυγόνο 40%'],
        [1, 1, '38.5', 140, 34, 96, 'little', 'Οξυγόνο 40%'],
    ];

    /**
     * What animals are on at home: [medicine, dose, how often, route, days ago
     * it started, days from today it ends (null: ongoing), notes].
     */
    private const MEDICATIONS = [
        ['Μελοξικάμη 1,5 mg/ml', '0,1 ml/kg', 'μία φορά την ημέρα', 'oral', 3, 2, 'Μετά το φαγητό.'],
        ['Αμοξικιλλίνη/κλαβουλανικό 250 mg', '½ δισκίο', 'δύο φορές την ημέρα', 'oral', 2, 5, null],
        ['Λεβοθυροξίνη 0,4 mg', '1 δισκίο', 'κάθε πρωί', 'oral', 120, null, 'Χρόνια αγωγή· επανέλεγχος T4 κάθε εξάμηνο.'],
        ['Οφθαλμικές σταγόνες', '1 σταγόνα', 'κάθε 8 ώρες', 'eye', 5, -1, 'Και στα δύο μάτια.'],
        ['Ωτικές σταγόνες', '3 σταγόνες', 'κάθε 12 ώρες', 'ear', 14, -7, null],
    ];

    /**
     * The prescriptions: [days ago it was issued, under the cascade?, notes,
     * [the medicines on it]]. A medicine is [name, the material it is in stock
     * as (or null), form, strength, quantity, dose, how often, route, days,
     * antimicrobial?].
     *
     * One of them names an antimicrobial, which is what makes a prescription
     * good for five days instead of three weeks — the rule the app stamps by
     * itself, and the one worth having a demo row for.
     */
    private const PRESCRIPTIONS = [
        [3, 'no', null, [
            ['Αμοξικιλλίνη/κλαβουλανικό 250 mg', 'Αμοξικιλλίνη/κλαβουλανικό 250 mg', 'δισκία', '250 mg',
                '1 κουτί 20 δισκίων', '½ δισκίο', 'δύο φορές την ημέρα', 'oral', 7, 'yes'],
            ['Μελοξικάμη 1,5 mg/ml', null, 'πόσιμο εναιώρημα', '1,5 mg/ml', '1 φιαλίδιο 10 ml',
                '0,1 ml/kg', 'μία φορά την ημέρα', 'oral', 5, 'no'],
        ]],
        [12, 'no', 'Επανέλεγχος σε δέκα ημέρες.', [
            ['Οφθαλμικές σταγόνες', 'Οφθαλμικές σταγόνες', 'σταγόνες', '0,3%', '1 φιαλίδιο',
                '1 σταγόνα', 'κάθε 8 ώρες', 'eye', 10, 'no'],
        ]],
        [25, 'yes', 'Χορήγηση εκτός αδείας κυκλοφορίας (κλιμάκωση, Καν. 2019/6 άρ. 112).', [
            ['Λεβοθυροξίνη 0,4 mg', null, 'δισκία', '0,4 mg', '2 κουτιά 100 δισκίων',
                '1 δισκίο', 'κάθε πρωί', 'oral', 90, 'no'],
            ['Ωτικές σταγόνες', 'Ωτικές σταγόνες', 'σταγόνες', null, '1 φιαλίδιο',
                '3 σταγόνες', 'κάθε 12 ώρες', 'ear', 14, 'no'],
        ]],
    ];

    /**
     * What the owners have asked for through the portal: [days from today for
     * the day asked, second choice, part of the day, how soon, reason, status,
     * the clinic's own note].
     *
     * Two waiting, so the menu's badge and the dashboard's queue have
     * something in them, and two answered, so the list's two halves are both
     * drawn. The note is the clinic's and is in no payload the owner reads.
     */
    private const REQUESTS = [
        [2, 4, 'morning', 'asap', 'Φαγούρα και κοκκινίλα στο αυτί', 'pending', null],
        [5, null, 'evening', 'this_week', 'Ετήσιο εμβόλιο', 'pending', null],
        [1, null, 'any', 'whenever', 'Κοπή νυχιών', 'declined', 'Κλειστά εκείνη την ημέρα· προτάθηκε η Πέμπτη.'],
        [9, null, 'midday', 'whenever', 'Έλεγχος δοντιών', 'withdrawn', null],
    ];

    /** For the first user (the demo clinic). */
    public function run(RecordService $records): void
    {
        Tenant::act((int) User::query()->min('id'), fn () => $this->seed($records));
    }

    private function seed(RecordService $records): void
    {
        $patients = Tenant::table('patients')->orderBy('patient_id')->pluck('patient_id')->all();
        $vets = Tenant::table('veterinarians')->orderBy('veterinarian_id')->pluck('veterinarian_id')->all();
        if (! $patients) {
            $this->command->warn('No patients: seed the clinic first.');

            return;
        }
        $vet = fn (int $i) => $vets ? $vets[$i % count($vets)] : null;
        $added = [];

        $added['cages'] = $this->cages($records);
        $added['hospitalizations'] = $this->stays($records, $patients, $vet);
        $added['hospital_entries'] = $this->sheet($records, $vet);
        $added['medications'] = $this->medications($records, $patients);
        $added['prescriptions'] = $this->prescriptions($records, $patients, $vet);
        $added['appointment_requests'] = $this->requests($records, $patients);

        foreach ($added as $table => $n) {
            $this->command->info($n ? "$table: $n added." : "$table: nothing to add.");
        }
    }

    private function cages(RecordService $records): int
    {
        $n = 0;
        foreach (self::CAGES as [$name, $kind, $notes]) {
            if (Tenant::table('cages')->where('name', $name)->exists()) {
                continue;
            }
            $records->create('cages', ['name' => $name, 'kind' => $kind, 'notes' => $notes]);
            $n++;
        }

        return $n;
    }

    /**
     * The ward. An animal is in hospital once, so the two open stays are given
     * to animals that have none — picked from the end of the list, away from
     * the first patients the other seeders work through.
     *
     * @param  string[]  $patients
     */
    private function stays(RecordService $records, array $patients, callable $vet): int
    {
        $busy = Tenant::table('hospitalizations')->where('status', 'in')->pluck('patient_id')->all();
        $free = array_values(array_diff(array_reverse($patients), $busy));
        $n = 0;
        foreach (self::STAYS as $i => [$inHours, $outHours, $status, $reason, $cage, $expected, $instructions]) {
            $open = $outHours === null;
            $patient = $open ? ($free[$i] ?? null) : $patients[($i * 3 + 1) % count($patients)];
            if ($patient === null) {
                continue; // a clinic with every animal already in hospital
            }
            // By the **reason** and not by the hour: the hour is counted from
            // now, so a second run would write it a few minutes apart and the
            // ward would fill up with the same animal.
            if (Tenant::table('hospitalizations')->where('reason', $reason)->exists()) {
                continue;
            }
            $in = CarbonImmutable::now()->subHours($inHours)->format('Y-m-d H:i:00');
            $records->create('hospitalizations', [
                'patient_id' => $patient,
                'admitted_at' => $in,
                'reason' => $reason,
                'cage_id' => Tenant::table('cages')->where('name', $cage)->value('cage_id'),
                'veterinarian_id' => $vet($i),
                'expected_discharge' => $expected === null ? null : CarbonImmutable::now()->addDays($expected)->format('Y-m-d'),
                'status' => $status,
                'discharged_at' => $open ? null : CarbonImmutable::now()->subHours($outHours)->format('Y-m-d H:i:00'),
                'instructions' => $instructions,
                'discharge_notes' => $open ? null : 'Σταθερό στο εξιτήριο. Οδηγίες και φάρμακα δόθηκαν στον ιδιοκτήτη.',
            ]);
            $n++;
        }

        return $n;
    }

    /** The rounds written on the two open stays, newest stay first as the ward lists them. */
    private function sheet(RecordService $records, callable $vet): int
    {
        // Each sheet row names **its own stay by the reason it came in for**,
        // and not the n-th open stay: the ward holds whatever else the clinic
        // has in it, and a round written up against the wrong animal is worse
        // than none. A stay that has been written up already is left alone,
        // whole — the hours here are counted from now, so no single row of it
        // would ever match itself on a second run.
        $open = [];
        foreach (self::STAYS as $i => $stay) {
            if ($stay[1] !== null) {
                continue; // over: a sheet is kept while the animal is in
            }
            $id = Tenant::table('hospitalizations')->where('reason', $stay[3])->value('stay_id');
            $open[$i] = $id !== null && ! Tenant::table('hospital_entries')->where('stay_id', $id)->exists() ? $id : null;
        }
        $n = 0;
        foreach (self::SHEET as $i => [$which, $hours, $temp, $pulse, $resp, $spo2, $food, $given]) {
            $stay = $open[$which] ?? null;
            if ($stay === null) {
                continue;
            }
            $at = CarbonImmutable::now()->subHours($hours)->format('Y-m-d H:00:00');
            $records->create('hospital_entries', [
                'stay_id' => $stay, 'checked_at' => $at, 'temperature_c' => $temp, 'pulse_bpm' => $pulse,
                'respiration_bpm' => $resp, 'spo2_pct' => $spo2, 'food' => $food, 'given' => $given,
                'urine' => 'normal', 'faeces' => $i % 3 === 0 ? 'soft' : 'normal', 'veterinarian_id' => $vet($i),
            ]);
            $n++;
        }

        return $n;
    }

    /** @param string[] $patients */
    private function medications(RecordService $records, array $patients): int
    {
        $n = 0;
        foreach (self::MEDICATIONS as $i => [$drug, $dose, $frequency, $route, $from, $until, $notes]) {
            $patient = $patients[($i * 2) % count($patients)];
            $start = CarbonImmutable::now()->subDays($from)->format('Y-m-d');
            if (Tenant::table('medications')->where('patient_id', $patient)->where('drug', $drug)->exists()) {
                continue;
            }
            $records->create('medications', [
                'patient_id' => $patient, 'drug' => $drug, 'dose' => $dose, 'frequency' => $frequency,
                'route' => $route, 'start_date' => $start,
                'end_date' => $until === null ? null : CarbonImmutable::now()->addDays($until)->format('Y-m-d'),
                'notes' => $notes,
            ]);
            $n++;
        }

        return $n;
    }

    /**
     * The prescriptions and what is on them. `valid_until` is not written: the
     * law sets it and the app stamps it from the medicines (StampValidity), so
     * seeding it by hand would be seeding a wrong answer.
     *
     * @param  string[]  $patients
     */
    private function prescriptions(RecordService $records, array $patients, callable $vet): int
    {
        $n = 0;
        foreach (self::PRESCRIPTIONS as $i => [$daysAgo, $cascade, $notes, $items]) {
            $patient = $patients[($i * 4 + 2) % count($patients)];
            $issued = CarbonImmutable::now()->subDays($daysAgo)->format('Y-m-d');
            if (Tenant::table('prescriptions')->where('patient_id', $patient)->where('issued_on', $issued)->exists()) {
                continue;
            }
            $id = $records->create('prescriptions', [
                'patient_id' => $patient, 'veterinarian_id' => $vet($i), 'issued_on' => $issued,
                'cascade_use' => $cascade, 'notes' => $notes,
            ])['id'];
            foreach ($items as [$medicine, $product, $form, $strength, $quantity, $dose, $frequency, $route, $days, $anti]) {
                $records->create('prescription_items', [
                    'prescription_id' => $id,
                    'product_id' => $product === null ? null : Tenant::table('products')->where('name', $product)->value('product_id'),
                    'medicine' => $medicine, 'form' => $form, 'strength' => $strength, 'quantity' => $quantity,
                    'dose' => $dose, 'frequency' => $frequency, 'route' => $route, 'days' => $days,
                    'antimicrobial' => $anti,
                ]);
            }
            $n++;
        }

        return $n;
    }

    /** @param string[] $patients */
    private function requests(RecordService $records, array $patients): int
    {
        $n = 0;
        foreach (self::REQUESTS as $i => [$day, $second, $part, $urgency, $reason, $status, $note]) {
            $patient = $patients[($i * 5 + 3) % count($patients)];
            $preferred = CarbonImmutable::now()->addDays($day)->format('Y-m-d');
            if (Tenant::table('appointment_requests')->where('patient_id', $patient)->where('preferred_date', $preferred)->exists()) {
                continue;
            }
            $records->create('appointment_requests', [
                'patient_id' => $patient, 'preferred_date' => $preferred,
                'second_date' => $second === null ? null : CarbonImmutable::now()->addDays($second)->format('Y-m-d'),
                'part_of_day' => $part, 'urgency' => $urgency, 'reason' => $reason, 'status' => $status, 'note' => $note,
            ]);
            $n++;
        }

        return $n;
    }
}
