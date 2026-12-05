<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\RecordService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Brings the demo clinic up to today [453].
 *
 *   php artisan db:seed --class=DemoRefreshSeeder --force
 *
 * The other demo seeders write a clinic **as of the day they ran**, and a
 * demo is shown on another day: the hours booked for «tomorrow» are behind
 * us and still say scheduled, the ward still holds the dog that was due out
 * on Thursday, its sheet stops three days ago, and an owner's «as soon as
 * possible» names a day that has gone. This walks the clinic forward to now:
 *
 *  - an appointment whose hour has passed is closed off — mostly completed,
 *    with the no-shows and cancellations a week has;
 *  - a completed appointment of the last fortnight is written up as a visit,
 *    one in two, as the diary seeder does;
 *  - a stay past its «Expected out» goes home on that day, the fortnight's
 *    stays that have ended are written (FINISHED, each with its sheet) so the
 *    ward's «Finished» half is not a month old, the ward is topped
 *    up to WARD animals from STAYS, and every open stay's sheet is filled in
 *    with the rounds (ROUNDS) since it was last written;
 *  - a pending request asking for a day gone by asks for one ahead instead;
 *  - and NEW_CLIENTS are registered — owners with a pet and a reminder that
 *    fell due a few days ago and nothing booked since — so the dashboard's
 *    «Missed reminders» has something in it, which a demo whose every pet is
 *    in the diary can never have.
 *
 * Every part is idempotent: what is already closed, written, discharged or
 * registered is left alone, so it can run every morning. For the first user
 * (the demo clinic), like the others. Nothing is sent to anybody.
 */
class DemoRefreshSeeder extends Seeder
{
    /** How many days back a completed appointment is still written up as a visit. */
    private const VISIT_DAYS = 14;

    /** How many animals the ward is topped up to. */
    private const WARD = 3;

    /** The hours of a ward round. */
    private const ROUNDS = [8, 14, 22];

    /**
     * Stays to admit while the ward is short: [hours ago, reason, days to the
     * expected discharge, instructions]. Each by its reason, at most once open.
     */
    private const STAYS = [
        [5, 'Τραυματισμός από αυτοκίνητο — παρακολούθηση', 2,
            'Αναλγησία κάθε 8 ώρες. Έλεγχος βλεννογόνων και αναπνοής σε κάθε γύρο.'],
        [30, 'Παγκρεατίτιδα — υγρά και αναλγησία', 3,
            'Ringer 3 ml/kg/h. Μαροπιτάντη 1 mg/kg SC μία φορά τη μέρα. Νηστεία ως νεωτέρας.'],
        [20, 'Πυομήτρα — μετεγχειρητική παρακολούθηση', 2,
            'Αμοξικιλλίνη/κλαβουλανικό IV ανά 12 ώρες. Έλεγχος τραύματος πρωί-βράδυ.'],
    ];

    /**
     * Stays that came and went in the last fortnight: [days ago it came in,
     * hours it stayed, status, reason, discharge summary]. Each by its reason,
     * at most once a fortnight — so a run every morning keeps the list as long.
     */
    private const FINISHED = [
        [2, 30, 'discharged', 'Γαστρεντερίτιδα — ενδοφλέβια υγρά',
            'Σταθερό, τρώει. Γαστρεντερική τροφή για 5 μέρες, επανέλεγχος σε μία εβδομάδα.'],
        [4, 8, 'discharged', 'Οβαριεκτομή — παραμονή ημέρας',
            'Ξύπνησε καλά. Κολάρο ως την αφαίρεση ραμμάτων σε 10 μέρες, αναλγητικό 3 μέρες.'],
        [6, 52, 'discharged', 'Δηλητηρίαση από ποντικοφάρμακο — βιταμίνη Κ1',
            'Χρόνοι πήξης φυσιολογικοί. Βιταμίνη Κ1 PO για 4 εβδομάδες, επανέλεγχος PT στο τέλος.'],
        [8, 20, 'referred', 'Γαστρική διάταση — σταθεροποίηση',
            'Αποσυμπίεση και υγρά. Παραπέμφθηκε σε κέντρο με 24ωρη χειρουργική κάλυψη.'],
        [10, 70, 'discharged', 'Κυστίτιδα με απόφραξη ουρήθρας',
            'Ούρησε μόνος μετά την αφαίρεση του καθετήρα. Τροφή ουροποιητικού, νερό σε αφθονία.'],
        [12, 26, 'discharged', 'Κρίση επιληψίας — παρακολούθηση',
            'Χωρίς νέα κρίση για 24 ώρες. Φαινοβαρβιτάλη δύο φορές τη μέρα, επίπεδα σε 2 εβδομάδες.'],
        [13, 6, 'discharged', 'Οδοντικός καθαρισμός και εξαγωγές',
            'Μαλακή τροφή για 5 μέρες. Αντιβίωση και αναλγητικό όπως συνταγογραφήθηκαν.'],
    ];

    /** What a round gives, in turn. */
    private const GIVEN = [
        'Μελοξικάμη 0,1 ml/kg SC', 'Ορός Ringer 50 ml/h', 'Αμοξικιλλίνη/κλαβουλανικό ½ δισκίο PO',
        'Μαροπιτάντη 1 mg/kg SC', 'Βουπρενορφίνη 0,02 mg/kg IV', 'Γαστρεντερική τροφή σε μικρές μερίδες',
    ];

    /**
     * New clients with nothing booked: [owner, phone, pet, days since the
     * reminder fell due, reminder]. Found again by the owner's name.
     */
    private const NEW_CLIENTS = [
        ['Αναστασία Ζαχαρίου', '6944123987', 'Ρούμπι', 4, 'Αναμνηστικό εμβόλιο κουταβιού'],
        ['Θεόδωρος Μαυρίδης', '6977345210', 'Τόφου', 11, 'Ετήσιο εμβόλιο λύσσας'],
        ['Ελπίδα Κωνσταντίνου', '6932876154', 'Μίνι', 19, 'Επανέλεγχος αιματολογικών'],
    ];

    public function run(RecordService $records): void
    {
        Tenant::act((int) User::query()->min('id'), fn () => $this->seed($records));
    }

    private function seed(RecordService $records): void
    {
        $vets = Tenant::table('veterinarians')->orderBy('veterinarian_id')->pluck('veterinarian_id')->all();
        $vet = fn (int $i) => $vets ? $vets[$i % count($vets)] : null;
        $now = CarbonImmutable::now();

        $done = [
            'appointments closed' => $this->closePast($now),
            'visits written' => $this->visits($records, $now),
            'stays discharged' => $this->discharge($records, $now),
            // The ward before the stays gone by: in a clinic short of animals
            // the open ward is what is read first.
            'stays admitted' => $this->admit($records, $vet, $now),
            'finished stays' => $this->finished($records, $vet, $now),
            'sheet rounds' => $this->rounds($records, $vet, $now),
            'requests moved' => $this->requests($now),
            'new clients' => $this->clients($records, $now),
        ];
        foreach ($done as $what => $n) {
            $this->command->info("$what: $n");
        }
    }

    /** Every hour gone that still says scheduled: completed, bar a no-show in ten and a cancellation in ten. */
    private function closePast(CarbonImmutable $now): int
    {
        $past = Tenant::table('appointments')->where('status', 'scheduled')
            ->where('start_time', '<', $now->format('Y-m-d H:i:s'))->orderBy('start_time')->pluck('appointment_id')->all();
        foreach ($past as $id) {
            $n = (int) preg_replace('/\D/', '', (string) $id);
            // The status alone, written straight: nothing is worked out from it
            // (no stock, books or messages hang off an appointment's status), and
            // an appointment whose pet was deleted could not pass as a whole card.
            Tenant::table('appointments')->where('appointment_id', $id)->update(['status' => match ($n % 10) {
                3 => 'no_show',
                7 => 'cancelled',
                default => 'completed',
            }]);
        }

        return count($past);
    }

    /** One in two completed appointments of the last fortnight, on its own day, as the diary writes them. */
    private function visits(RecordService $records, CarbonImmutable $now): int
    {
        $done = Tenant::table('appointments as a')->where('a.status', 'completed')
            ->whereNotNull('a.patient_id')
            ->where('a.start_time', '>=', $now->subDays(self::VISIT_DAYS)->format('Y-m-d 00:00:00'))
            ->where('a.start_time', '<', $now->format('Y-m-d H:i:s'))
            ->whereNotExists(fn ($q) => $q->from('clinical_history as h')->selectRaw('1')
                ->whereColumn('h.user_id', 'a.user_id')->whereColumn('h.appointment_id', 'a.appointment_id'))
            ->orderBy('a.start_time')->get(['a.appointment_id', 'a.patient_id', 'a.start_time'])->all();
        $n = 0;
        foreach ($done as $i => $a) {
            if ((int) preg_replace('/\D/', '', (string) $a->appointment_id) % 2 === 1) {
                continue; // not every visit is written up
            }
            $day = substr((string) $a->start_time, 0, 10);
            [$complaint, $diagnosis, $treatment] = DemoDiarySeeder::VISITS[($i + (int) substr($day, 8, 2)) % count(DemoDiarySeeder::VISITS)];
            $records->create('clinical_history', [
                'patient_id' => $a->patient_id, 'appointment_id' => $a->appointment_id, 'visit_date' => $day,
                'weight_kg' => number_format(3 + (((int) substr($day, 8, 2) + $i * 7) % 340) / 10, 2, '.', ''),
                'complaint' => $complaint, 'diagnosis' => $diagnosis, 'treatment' => $treatment,
            ]);
            $n++;
        }

        return $n;
    }

    /** A stay past its «Expected out» went home that day at noon (or now, if noon is still ahead). */
    private function discharge(RecordService $records, CarbonImmutable $now): int
    {
        $late = Tenant::table('hospitalizations')->where('status', 'in')
            ->whereNotNull('expected_discharge')->where('expected_discharge', '<', $now->format('Y-m-d'))
            ->get(['stay_id', 'admitted_at', 'expected_discharge'])->all();
        foreach ($late as $stay) {
            $out = CarbonImmutable::parse($stay->expected_discharge.' 12:00:00');
            $in = CarbonImmutable::parse((string) $stay->admitted_at);
            $out = $out->lessThanOrEqualTo($in) ? $in->addHours(2) : $out;
            $this->change($records, 'hospitalizations', 'stay_id', (string) $stay->stay_id, [
                'status' => 'discharged', 'discharged_at' => $out->min($now)->format('Y-m-d H:i:00'),
                'discharge_notes' => 'Σταθερό στο εξιτήριο. Οδηγίες και φάρμακα δόθηκαν στον ιδιοκτήτη.',
            ]);
        }

        return count($late);
    }

    /**
     * FINISHED, each on its day: an animal with no stay of its own in the last
     * month, admitted at a round's hour, with the sheet it was kept on. A stay
     * whose day has not come round in the clinic's fortnight is left out, and
     * so is the pet of a new client (NEW_CLIENTS), who was not one then — nor
     * would a second run the same morning then find animals the first had not.
     */
    private function finished(RecordService $records, callable $vet, CarbonImmutable $now): int
    {
        $cages = Tenant::table('cages')->orderBy('cage_id')->pluck('cage_id')->all();
        $new = array_column(self::NEW_CLIENTS, 2);
        $n = 0;
        foreach (self::FINISHED as $i => [$daysAgo, $hours, $status, $reason, $summary]) {
            $in = $now->subDays($daysAgo)->setTime(self::ROUNDS[$i % 2], 0);
            $out = $in->addHours($hours);
            if ($out->greaterThan($now) || Tenant::table('hospitalizations')->where('reason', $reason)
                ->where('admitted_at', '>=', $now->subDays(self::VISIT_DAYS)->format('Y-m-d 00:00:00'))->exists()) {
                continue;
            }
            $busy = Tenant::table('hospitalizations')->where(fn ($q) => $q->where('status', 'in')
                ->orWhere('admitted_at', '>=', $now->subDays(30)->format('Y-m-d H:i:s')))->pluck('patient_id')->all();
            // Spread over the clinic's animals rather than the newest few, which
            // the open ward is drawn from.
            $free = fn () => Tenant::table('patients')->whereNull('died_on')->whereNotIn('patient_id', array_filter($busy))
                ->whereNotIn('name', $new)->orderBy('patient_id');
            $patient = $free()->skip(5 + $i * 9)->value('patient_id') ?? $free()->value('patient_id');
            if ($patient === null) {
                continue;
            }
            $stay = $records->create('hospitalizations', [
                'patient_id' => $patient, 'admitted_at' => $in->format('Y-m-d H:i:00'), 'reason' => $reason,
                'cage_id' => $cages ? $cages[$i % count($cages)] : null, 'veterinarian_id' => $vet($i),
                'status' => $status, 'expected_discharge' => $out->format('Y-m-d'),
                'discharged_at' => $out->format('Y-m-d H:i:00'), 'discharge_notes' => $summary,
            ]);
            for ($day = $in->startOfDay(); $day->lessThanOrEqualTo($out); $day = $day->addDay()) {
                foreach (self::ROUNDS as $hour) {
                    $at = $day->setTime($hour, 0);
                    if ($at->lessThan($in) || $at->greaterThan($out)) {
                        continue;
                    }
                    $k = (int) floor($in->diffInHours($at) / 8);
                    $records->create('hospital_entries', [
                        'stay_id' => $stay['id'], 'checked_at' => $at->format('Y-m-d H:i:00'),
                        'temperature_c' => number_format(max(38.4, 39.3 - 0.15 * $k), 1, '.', ''),
                        'pulse_bpm' => max(90, 126 - 4 * $k), 'respiration_bpm' => max(22, 34 - 2 * $k),
                        'spo2_pct' => min(99, 94 + $k),
                        'food' => ['none', 'little', 'half', 'all'][min(3, intdiv($k, 2))],
                        'urine' => 'normal', 'faeces' => $k % 3 === 0 ? 'soft' : 'normal',
                        'given' => self::GIVEN[($k + $i) % count(self::GIVEN)], 'veterinarian_id' => $vet($k + $i),
                    ]);
                }
            }
            $n++;
        }

        return $n;
    }

    /** The ward topped up to WARD, each new stay in an empty cage, for a pet not in already. */
    private function admit(RecordService $records, callable $vet, CarbonImmutable $now): int
    {
        $n = 0;
        foreach (self::STAYS as $i => [$hours, $reason, $days, $instructions]) {
            if (Tenant::table('hospitalizations')->where('status', 'in')->count() >= self::WARD) {
                break;
            }
            if (Tenant::table('hospitalizations')->where('status', 'in')->where('reason', $reason)->exists()) {
                continue;
            }
            // Not an animal in already, nor one that went home this week: the
            // dog discharged yesterday back today for something else reads as
            // a seeder, not a ward.
            $busy = Tenant::table('hospitalizations')->where(fn ($q) => $q->where('status', 'in')
                ->orWhere('discharged_at', '>=', $now->subDays(7)->format('Y-m-d H:i:s')))->pluck('patient_id')->all();
            $patient = Tenant::table('patients')->whereNull('died_on')->whereNotIn('patient_id', array_filter($busy))
                ->orderByDesc('patient_id')->value('patient_id');
            $full = Tenant::table('hospitalizations')->where('status', 'in')->whereNotNull('cage_id')->pluck('cage_id')->all();
            $cage = Tenant::table('cages')->whereNotIn('cage_id', $full)->orderBy('cage_id')->value('cage_id');
            if ($patient === null) {
                continue;
            }
            $in = $now->subHours($hours)->setTime((int) $now->subHours($hours)->format('H'), 0);
            $records->create('hospitalizations', [
                'patient_id' => $patient, 'admitted_at' => $in->format('Y-m-d H:i:00'), 'reason' => $reason,
                'cage_id' => $cage, 'veterinarian_id' => $vet($i), 'status' => 'in',
                'expected_discharge' => $now->addDays($days)->format('Y-m-d'), 'instructions' => $instructions,
            ]);
            $n++;
        }

        return $n;
    }

    /**
     * The rounds every open stay is owed since it was last written up (or
     * since it came in), at the ward's hours, up to now. The figures settle
     * as the stay goes on, as a recovering animal's do.
     */
    private function rounds(RecordService $records, callable $vet, CarbonImmutable $now): int
    {
        $n = 0;
        foreach (Tenant::table('hospitalizations')->where('status', 'in')->get(['stay_id', 'admitted_at'])->all() as $stay) {
            $in = CarbonImmutable::parse((string) $stay->admitted_at);
            $last = Tenant::table('hospital_entries')->where('stay_id', $stay->stay_id)->max('checked_at');
            $from = $last === null ? $in : CarbonImmutable::parse((string) $last);
            for ($day = $from->startOfDay(); $day->lessThanOrEqualTo($now); $day = $day->addDay()) {
                foreach (self::ROUNDS as $hour) {
                    $at = $day->setTime($hour, 0);
                    if ($at->lessThanOrEqualTo($from) || $at->greaterThan($now)) {
                        continue;
                    }
                    $k = (int) floor($in->diffInHours($at) / 8); // rounds into the stay
                    $records->create('hospital_entries', [
                        'stay_id' => $stay->stay_id, 'checked_at' => $at->format('Y-m-d H:i:00'),
                        'temperature_c' => number_format(max(38.3, 39.4 - 0.15 * $k), 1, '.', ''),
                        'pulse_bpm' => max(92, 130 - 4 * $k), 'respiration_bpm' => max(22, 36 - 2 * $k),
                        'spo2_pct' => min(99, 93 + $k),
                        'food' => ['none', 'little', 'half', 'all'][min(3, intdiv($k, 2))],
                        'urine' => 'normal', 'faeces' => $k % 3 === 0 ? 'soft' : 'normal',
                        'given' => self::GIVEN[$k % count(self::GIVEN)], 'veterinarian_id' => $vet($k),
                    ]);
                    $n++;
                }
            }
        }

        return $n;
    }

    /**
     * An update as the card makes it: the whole stored row with the changes
     * over it, since a save is validated as the full record.
     *
     * @param  array<string, mixed>  $changes
     */
    private function change(RecordService $records, string $table, string $pk, string $id, array $changes): void
    {
        $stored = (array) Tenant::table($table)->where($pk, $id)->first();
        $records->update($table, $id, [...array_map(fn ($v) => $v === null ? null : (string) $v, $stored), ...$changes]);
    }

    /** A pending ask for a day gone by asks for one of the coming days instead. */
    private function requests(CarbonImmutable $now): int
    {
        $stale = Tenant::table('appointment_requests')->where('status', 'pending')
            ->where('preferred_date', '<', $now->format('Y-m-d'))->orderBy('request_id')->pluck('request_id')->all();
        foreach ($stale as $i => $id) {
            $day = $now->addDays(1 + $i * 2);
            if ($day->isSunday()) {
                $day = $day->addDay();
            }
            Tenant::table('appointment_requests')->where('request_id', $id)
                ->update(['preferred_date' => $day->format('Y-m-d'), 'second_date' => null]);
        }

        return count($stale);
    }

    /** NEW_CLIENTS, each with one pet, one one-time reminder a few days gone, and nothing booked. */
    private function clients(RecordService $records, CarbonImmutable $now): int
    {
        $species = Tenant::table('species')->orderBy('species_id')->value('species_id');
        $n = 0;
        foreach (self::NEW_CLIENTS as [$owner, $phone, $pet, $daysAgo, $title]) {
            if ($species === null || Tenant::table('owners')->where('name', $owner)->exists()) {
                continue;
            }
            $o = $records->create('owners', ['name' => $owner, 'phone' => $phone]);
            $p = $records->create('patients', ['name' => $pet, 'owner_id' => $o['id'], 'species_id' => $species]);
            // Saving it writes its notification (RegenerateNotifications).
            $records->create('reminders', ['patient_id' => $p['id'], 'title' => $title,
                'start_date' => $now->subDays($daysAgo)->format('Y-m-d')]);
            $n++;
        }

        return $n;
    }
}
