<?php

namespace Database\Seeders;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\ActivityService;
use App\Support\Registry;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The demo clinic's activity log [347]:
 *
 *   php artisan db:seed --class=DemoActivitySeeder --force
 *
 * A few working days of what a practice's people do — appointments booked
 * and moved, owners told, visits written, payments taken, files added — by
 * the clinic's **own** people, about its **own** records: every line names a
 * real appointment, patient or owner of the demo clinic, so its link opens
 * the record it says. Only the deletions name what is not there, which is
 * what a deletion is.
 *
 * **Who** is the practice's people as they stand (the account holder and its
 * colleagues): the log is about who did what, so a practice of one has none
 * and this stops — run DemoChatSeeder first, which gives the demo its three
 * colleagues.
 *
 * **It clears the clinic's log first**, as the chat's seeder clears the room:
 * a log is read as one story, and a second copy threaded through it by the
 * hour would be nonsense. A fixed seed makes every run the same days.
 *
 * Every line is written through `ActivityService::record` with the clock
 * moved to when it happened (`Carbon::setTestNow`), so it is named, signed
 * and stamped exactly as the app writes it — and **today stops at now**: a
 * line stamped this afternoon would read as the future to a demo shown at
 * nine in the morning.
 *
 * The owner is left a few of the others' acts behind, so the demo opens with
 * a figure on the button; the colleagues have seen it all.
 */
class DemoActivitySeeder extends Seeder
{
    /** Days back from today, today included. */
    private const DAYS = 5;

    /** Acts on a whole day; today has its share of the hours gone by. */
    private const PER_DAY = 22;

    /**
     * What a practice does, and how often — [action, table, weight]. The
     * table is where a record is picked from for the line to name.
     */
    private const ACTS = [
        ['created', 'appointments', 5],
        ['updated', 'appointments', 3],
        ['told_sms', 'appointments', 3],
        ['told_email', 'appointments', 2],
        ['created', 'clinical_history', 4],
        ['created', 'payments', 3],
        ['created', 'charges', 1],
        ['updated', 'patients', 1],
        ['file_added', 'patients', 1],
        ['created', 'reminders', 1],
        ['updated', 'owners', 1],
        ['owner_link_sent', 'owners', 1],
        ['created', 'stock_batches', 1],
        ['created', 'hospitalizations', 1],
        ['created', 'prescriptions', 1],
        ['deleted', 'appointments', 1],
        ['request_booked', 'appointment_requests', 1],
    ];

    /** What a file added was, as a clinic titles one. */
    private const FILES = ['Αιματολογική εξέταση', 'Ακτινογραφία θώρακα', 'Υπερηχογράφημα κοιλίας', 'Βιοχημικός έλεγχος', 'Κυτταρολογική'];

    /** How many of the others' acts the owner is left behind on. */
    private const OWNER_BEHIND = 4;

    public function run(ActivityService $activity, UserRepository $users): void
    {
        $owner = User::findOrFail((int) User::query()->min('id'));
        $people = [$owner, ...array_map(fn ($p) => User::findOrFail((int) $p->id), $users->peopleOf((int) $owner->id))];
        if (count($people) < 2) {
            throw new RuntimeException('DemoActivitySeeder: the demo clinic has nobody but its owner — run DemoChatSeeder first.');
        }

        Tenant::act((int) $owner->id, fn () => $this->seed($activity, $owner, $people));
    }

    /** @param  array<int, User>  $people */
    private function seed(ActivityService $activity, User $owner, array $people): void
    {
        $gone = Tenant::table('activity_log')->delete();
        if ($gone > 0) {
            $this->command->info("Cleared {$gone} line(s).");
        }
        $pool = $this->records();
        $acts = array_values(array_filter(self::ACTS, fn (array $act) => ($pool[$act[1]] ?? []) !== []));
        $weights = array_sum(array_column($acts, 2));
        mt_srand(342);
        // The clock as it was found, to be put back: a test (or anything else)
        // that froze it must not find it running again afterwards.
        $clock = Carbon::getTestNow();

        $now = CarbonImmutable::now();
        $written = 0;
        for ($back = self::DAYS - 1; $back >= 0; $back--) {
            $day = $now->subDays($back)->startOfDay();
            $from = $day->setTime(8, 15);
            $until = $back === 0 ? $now->subMinutes(5) : $day->setTime(19, 0);
            if ($until <= $from) {
                continue;
            }
            $span = $until->getTimestamp() - $from->getTimestamp();
            $count = $back === 0 ? max(1, (int) round(self::PER_DAY * $span / (10 * 3600 + 45 * 60))) : self::PER_DAY;
            $moments = [];
            for ($i = 0; $i < $count; $i++) {
                $moments[] = $from->getTimestamp() + mt_rand(0, $span);
            }
            sort($moments);
            foreach ($moments as $moment) {
                [$action, $table] = $this->pick($acts, $weights);
                $id = $pool[$table][mt_rand(0, count($pool[$table]) - 1)];
                Carbon::setTestNow(CarbonImmutable::createFromTimestamp($moment, $now->getTimezone()));
                $this->write($activity, $people[mt_rand(0, count($people) - 1)], $action, $table, $id);
                $written++;
            }
        }
        Carbon::setTestNow($clock);

        $this->settle($owner, $people);
        $this->command->info(sprintf('Wrote %d line(s) over %d day(s) by %d people.', $written, self::DAYS, count($people)));
    }

    /**
     * One line. A deletion names a real appointment's animal and a moment, and
     * an id that is nobody's — the record it speaks of is, after all, gone.
     */
    private function write(ActivityService $activity, User $by, string $action, string $table, string $id): void
    {
        if ($action === 'deleted') {
            $named = Tenant::table('appointments as a')
                ->join('patients as p', fn ($j) => Tenant::on($j, 'p.patient_id', 'a.patient_id'))
                ->where('a.appointment_id', $id)->value('p.name');
            $activity->record($by, false, 'deleted', $table, 'A9'.mt_rand(100, 999),
                trim(($named ?? '').' · '.now()->addDays(mt_rand(1, 6))->format('Y-m-d').' '.sprintf('%02d:%02d', mt_rand(9, 18), mt_rand(0, 1) * 30), ' ·'));

            return;
        }
        $detail = match ($action) {
            'file_added' => self::FILES[mt_rand(0, count(self::FILES) - 1)],
            default => null,
        };
        $activity->record($by, false, $action, $table, $id, null, $detail);
    }

    /**
     * The demo's own records a line may name, by table — the appointments of
     * the weeks around today rather than the clinic's whole history.
     *
     * @return array<string, array<int, string>>
     */
    private function records(): array
    {
        $today = CarbonImmutable::today();
        $pool = [];
        foreach (array_unique(array_column(self::ACTS, 1)) as $table) {
            $pk = Registry::get($table)['pk'];
            $q = Tenant::table($table)->orderBy($pk)->limit(200);
            if ($table === 'appointments') {
                $q->whereBetween('start_time', [$today->subDays(7)->format('Y-m-d'), $today->addDays(14)->format('Y-m-d')]);
            }
            $pool[$table] = array_map('strval', $q->pluck($pk)->all());
        }

        return $pool;
    }

    /**
     * @param  array<int, array{0: string, 1: string, 2: int}>  $acts
     * @return array{0: string, 1: string}
     */
    private function pick(array $acts, int $weights): array
    {
        $roll = mt_rand(1, $weights);
        foreach ($acts as [$action, $table, $weight]) {
            $roll -= $weight;
            if ($roll <= 0) {
                return [$action, $table];
            }
        }

        return [$acts[0][0], $acts[0][1]];
    }

    /**
     * Everybody but the owner has seen it all; the owner is a few of the
     * others' acts behind, so the button carries a figure the first time.
     *
     * @param  array<int, User>  $people
     */
    private function settle(User $owner, array $people): void
    {
        $newest = (int) Tenant::table('activity_log')->max('id');
        foreach ($people as $person) {
            if ((int) $person->id !== (int) $owner->id) {
                DB::table('users')->where('id', $person->id)->update(['activity_seen_id' => $newest]);
            }
        }
        $others = Tenant::table('activity_log')
            ->where(fn ($q) => $q->whereNull('person_id')->orWhere('person_id', '<>', $owner->id))
            ->orderByDesc('id')->limit(self::OWNER_BEHIND + 1)->pluck('id')->all();
        $seen = count($others) > self::OWNER_BEHIND ? (int) end($others) : 0;
        DB::table('users')->where('id', $owner->id)->update(['activity_seen_id' => $seen]);
    }
}
