<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\RecordService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * A diary with a clinic's day in it [251], and the visits the past half of it
 * left behind.
 *
 *   php artisan db:seed --class=DemoDiarySeeder
 *
 * The demo clinic had about one appointment a day, so the one page it is
 * looked at on — the week — read as a practice nobody goes to, and the hours
 * that make a calendar worth drawing (two vets working at once, a morning
 * full and an evening empty, the odd no-show) were not in it at all. This
 * fills the weeks around today: BACK weeks behind, AHEAD in front, Monday to
 * Friday full, Saturday morning only, Sunday closed.
 *
 * The hours are **worked out, not drawn from a hat**: every appointment is
 * given a room and a slot of its own, so the week has no two animals in one
 * room at one hour — which VetPal allows and says so in amber, and which a
 * demo should show once by hand rather than fifty times by accident.
 *
 * What is past is mostly **done**: a completed appointment is what a visit
 * hangs off, so a share of them leave a clinical history behind, which is
 * what fills the patients' own cards. What is ahead is scheduled, bar the odd
 * cancellation. Nothing is sent to anybody: the owners are told about an
 * appointment by the clinic pressing the button, and a seeder is not the
 * clinic.
 *
 * It **tops up** rather than refusing, by the day: a day that already holds
 * FULL_DAY appointments is left alone, so a second run adds nothing and a
 * clinic with a thin diary gets the rest of it. Dates are counted from today,
 * so it is always this week that fills.
 *
 * It expects a seeded clinic (owners, patients, vets, rooms); run the other
 * demo seeders first.
 */
class DemoDiarySeeder extends Seeder
{
    /** The window it fills, in whole weeks either side of this one. */
    private const BACK = 6;

    private const AHEAD = 3;

    /** A day holding this many already is a day somebody has filled in. */
    private const FULL_DAY = 6;

    /**
     * The slots of a working day, in minutes after midnight, and how long each
     * appointment is. A clinic's morning is busier than its afternoon and
     * nothing is booked over the two hours in the middle — which is what a
     * Greek practice's day looks like and, drawn, is what tells a week apart
     * from a grid.
     */
    private const SLOTS = [
        [8 * 60, 30], [8 * 60 + 30, 30], [9 * 60, 30], [9 * 60 + 30, 45], [10 * 60 + 15, 30],
        [10 * 60 + 45, 45], [11 * 60 + 30, 30], [12 * 60, 60],
        [16 * 60, 30], [16 * 60 + 30, 30], [17 * 60, 45], [17 * 60 + 45, 30],
        [18 * 60 + 15, 30], [18 * 60 + 45, 45], [19 * 60 + 30, 30],
    ];

    /** Saturday is a morning: the first few slots and no more. */
    private const SATURDAY_SLOTS = 4;

    /** What animals come in for, in the clinic's own words. */
    private const REASONS = [
        'Κλινική εξέταση', 'Ετήσιος εμβολιασμός', 'Επανέλεγχος', 'Αποπαρασίτωση',
        'Εμβόλιο λύσσας', 'Καθαρισμός δοντιών', 'Αφαίρεση ραμμάτων', 'Κοψίματα νυχιών',
        'Φαγούρα και δερματικό πρόβλημα', 'Εμετοί από χθες', 'Χωλότητα στο πίσω πόδι',
        'Έλεγχος αυτιών', 'Αιματολογικός έλεγχος', 'Υπέρηχος κοιλίας', 'Προεγχειρητικός έλεγχος',
        'Στείρωση', 'Τοποθέτηση microchip', 'Παρακολούθηση βάρους', 'Οφθαλμολογικός έλεγχος',
        'Εμβόλιο γάτας RCP',
    ];

    /** And what the visit it became says: [complaint, diagnosis, treatment]. */
    private const VISITS = [
        ['Εμετοί και ανορεξία από χθες', 'Οξεία γαστρεντερίτιδα', 'Υγρά υποδορίως, αντιεμετικό, γαστρεντερική τροφή για πέντε ημέρες.'],
        ['Φαγούρα και κοκκινίλα στην κοιλιά', 'Αλλεργική δερματίτιδα', 'Αντιισταμινικό, λουτρά με χλωρεξιδίνη δύο φορές την εβδομάδα.'],
        ['Χωλότητα στο αριστερό πίσω', 'Θλάση — χωρίς κάταγμα στην ακτινογραφία', 'Αναλγησία πέντε ημερών και περιορισμένη άσκηση.'],
        ['Ετήσιος έλεγχος', 'Κλινικά υγιές', 'Εμβολιασμός και αποπαρασίτωση· επανέλεγχος σε έναν χρόνο.'],
        ['Κακοσμία και ξύσιμο αυτιού', 'Ωτίτιδα από ζυμομύκητες', 'Καθαρισμός και ωτικές σταγόνες για δέκα ημέρες.'],
        ['Πολυδιψία τον τελευταίο μήνα', 'Υποψία χρόνιας νεφρικής νόσου — αιματολογικός έλεγχος', 'Νεφρική δίαιτα, επανέλεγχος ουρίας και κρεατινίνης σε έναν μήνα.'],
        ['Προεγχειρητικός έλεγχος', 'Κατάλληλο για αναισθησία', 'Νηστεία από τα μεσάνυχτα· χειρουργείο το πρωί.'],
        ['Έλεγχος μετά το χειρουργείο', 'Το τραύμα επουλώνεται κανονικά', 'Αφαίρεση ραμμάτων σε τρεις ημέρες.'],
        ['Βήχας τις τελευταίες ημέρες', 'Λοίμωξη ανώτερου αναπνευστικού', 'Αντιβίωση επτά ημερών και ηρεμία.'],
        ['Έλεγχος βάρους', 'Υπέρβαρο', 'Μείωση μερίδας κατά 20% και ζύγισμα κάθε μήνα.'],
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
        $rooms = Tenant::table('rooms')->orderBy('room_id')->pluck('room_id')->all();
        if (! $patients || ! $rooms) {
            $this->command->warn('No patients or no rooms: seed the clinic first.');

            return;
        }
        $monday = CarbonImmutable::today()->startOfWeek();
        $from = $monday->subWeeks(self::BACK);
        $days = (self::BACK + self::AHEAD + 1) * 7;
        $now = CarbonImmutable::now();
        [$booked, $visits, $n] = [0, 0, 0];

        for ($d = 0; $d < $days; $d++) {
            $day = $from->addDays($d);
            $weekday = (int) $day->format('N');
            if ($weekday === 7) {
                continue; // closed
            }
            $slots = $weekday === 6 ? array_slice(self::SLOTS, 0, self::SATURDAY_SLOTS) : self::SLOTS;
            $date = $day->format('Y-m-d');
            if (Tenant::table('appointments')->whereBetween('start_time', ["$date 00:00:00", "$date 23:59:59"])->count() >= self::FULL_DAY) {
                continue; // a day somebody has already filled in
            }
            // Not every slot of every day: a diary with no gaps in it is as
            // unlike a clinic as one with nothing in it. The gap walks through
            // the day as the days go by, so no two weeks are drawn alike.
            foreach ($slots as $i => [$minute, $length]) {
                if (($i + $d) % 5 === 4) {
                    continue;
                }
                $n++;
                $start = $day->setTime(intdiv($minute, 60), $minute % 60);
                // The slot itself is the guard, and not the day: a Saturday is
                // three appointments long and would never reach a day's worth,
                // so a day-count alone had this seeder filling every Saturday
                // again on every run.
                if (Tenant::table('appointments')->where('start_time', $start->format('Y-m-d H:i:00'))->exists()) {
                    continue;
                }
                $patient = $patients[($d * 7 + $i * 3) % count($patients)];
                $records->create('appointments', [
                    'patient_id' => $patient,
                    'start_time' => $start->format('Y-m-d H:i:00'),
                    'end_time' => $start->addMinutes($length)->format('Y-m-d H:i:00'),
                    'status' => $this->status($start, $now, $n),
                    'reason' => self::REASONS[($d * 3 + $i) % count(self::REASONS)],
                    'veterinarian_id' => $vets ? $vets[($d + $i) % count($vets)] : null,
                    // One room per slot of the day, so the same hour is never
                    // two animals in one room — the thing a clinic is warned
                    // about, and which a demo should not be full of.
                    'room_id' => $rooms[$i % count($rooms)],
                ]);
                $booked++;
            }
            $visits += $this->visitsOf($records, $date, $now);
        }

        $this->command->info("appointments: $booked added.");
        $this->command->info("clinical_history: $visits added.");
    }

    /**
     * What became of an hour: what is ahead is booked, what is behind is
     * mostly done — with the cancellations and the no-shows a real week has,
     * and the odd one nobody ever closed off.
     */
    private function status(CarbonImmutable $start, CarbonImmutable $now, int $n): string
    {
        if ($start > $now) {
            return $n % 11 === 0 ? 'cancelled' : 'scheduled';
        }

        return match (true) {
            $n % 13 === 0 => 'no_show',
            $n % 7 === 0 => 'cancelled',
            $n % 17 === 0 => 'scheduled', // never closed off: the list's own reminder
            default => 'completed',
        };
    }

    /**
     * The visits a finished day left behind: a share of what was completed,
     * each on its own appointment, so the visit's card says which hour it was
     * and the appointment's says what came of it. Weight is written on every
     * one — it is what the patient's own chart is drawn from.
     */
    private function visitsOf(RecordService $records, string $date, CarbonImmutable $now): int
    {
        if ($date > $now->format('Y-m-d')) {
            return 0;
        }
        $done = Tenant::table('appointments')->where('status', 'completed')
            ->whereBetween('start_time', ["$date 00:00:00", "$date 23:59:59"])
            ->orderBy('start_time')->get(['appointment_id', 'patient_id'])->all();
        $n = 0;
        foreach ($done as $i => $appointment) {
            if ($i % 2 === 1) {
                continue; // not every visit is written up on the day
            }
            if (Tenant::table('clinical_history')->where('appointment_id', $appointment->appointment_id)->exists()) {
                continue;
            }
            [$complaint, $diagnosis, $treatment] = self::VISITS[($i + (int) substr($date, 8, 2)) % count(self::VISITS)];
            $records->create('clinical_history', [
                'patient_id' => $appointment->patient_id,
                'appointment_id' => $appointment->appointment_id,
                'visit_date' => $date,
                'weight_kg' => number_format(3 + (((int) substr($date, 8, 2) + $i * 7) % 340) / 10, 2, '.', ''),
                'complaint' => $complaint,
                'diagnosis' => $diagnosis,
                'treatment' => $treatment,
            ]);
            $n++;
        }

        return $n;
    }
}
