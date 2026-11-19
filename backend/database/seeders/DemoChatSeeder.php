<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\ChatService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The demo clinic's own conversation [327]:
 *
 *   php artisan db:seed --class=DemoChatSeeder
 *
 * The chat is the one feature a clinic of **one login** cannot be shown at
 * all — the button is not even drawn where there is nobody to talk to
 * (App\Services\ChatService::exists) — so this seeder makes the demo a
 * practice with people in it first and gives them a week of corridor talk
 * second.
 *
 * **The three colleagues are real sign-ins** with a random password nobody
 * holds: they exist so the room has voices, so the owner's People card has
 * rows, and so «ΜΠ» in a circle means somebody. They are matched by address,
 * so running this twice makes no second Μαρία.
 *
 * **It clears the room first**, unlike the other demo seeders, which top up:
 * a conversation is read as one thing and a second copy of it interleaved by
 * the hour would read as nonsense. Running it again gives the same week.
 *
 * The hours are the point of it: every message is written through
 * `ChatService::send` with the clock moved to when it was said
 * (`Carbon::setTestNow`, which is what `now()` answers), so the rows carry
 * the day and the hour they belong to and the dock draws its day lines,
 * its run-ons and its times out of real data rather than out of a fixture.
 * Everything else the service does — the trim, the length, the author taken
 * from the signed-in row — happens here exactly as it does in the app.
 *
 * What is said is deliberately **corridor talk**: an owner who rang back, a
 * cage that is free, a late appointment, the courier. Nothing in here is a
 * clinical record, which is the line the whole feature is drawn along — the
 * visit and the patient's card are what a practice answers for.
 */
class DemoChatSeeder extends Seeder
{
    /** The people who talk: [email, name, what they do here]. */
    private const PEOPLE = [
        ['maria.p@vetpal.net', 'Μαρία Παπαδοπούλου', 'reception'],
        ['petros.s@vetpal.net', 'Δρ. Πέτρος Σαββίδης', 'vet'],
        ['ioanna.m@vetpal.net', 'Δρ. Ιωάννα Μελετίου', 'vet'],
    ];

    /**
     * The week, as [days ago, hour, minute, who, what]. `who` is 'owner' for
     * the account holder and one of the addresses above for a colleague.
     *
     * Read down a day and it is a morning in a practice: who is in, what is
     * late, which cage is free, what the courier brought. The last few are
     * left unread for the owner (see `seed`), so the bar's figure has
     * something in it the first time the demo is opened.
     */
    private const SAID = [
        // ── Πριν από πέντε ημέρες ───────────────────────────────────────
        [5, 8, 42, 'maria.p@vetpal.net', 'Καλημέρα σε όλους! Άνοιξα, ο καφές είναι έτοιμος.'],
        [5, 8, 44, 'owner', 'Καλημέρα Μαρία. Έρχομαι σε δέκα λεπτά, έχει κίνηση στη Μεσογείων.'],
        [5, 9, 5, 'petros.s@vetpal.net', 'Καλημέρα. Ξεκινάω με τη στείρωση του Άρη, θα είμαι στο χειρουργείο ως τις 10.'],
        [5, 9, 6, 'maria.p@vetpal.net', 'Ελήφθη, δεν σου κλείνω τίποτα μέχρι τις 10:30.'],
        [5, 9, 48, 'ioanna.m@vetpal.net', 'Ήρθε η κυρία με τον Σνούπι χωρίς ραντεβού, λέει ότι κουτσαίνει από χθες. Τον παίρνω εγώ.'],
        [5, 9, 50, 'maria.p@vetpal.net', 'Ωραία, του ανοίγω επίσκεψη.'],
        [5, 11, 12, 'petros.s@vetpal.net', 'Ο Άρης ξύπνησε, όλα καλά. Τον βάζω στο Κλουβί 2 να συνέλθει.'],
        [5, 11, 13, 'owner', 'Μπράβο. Να πάρουμε την ιδιοκτήτρια να μην αγχώνεται.'],
        [5, 11, 20, 'maria.p@vetpal.net', 'Την πήρα, θα περάσει στις 6 να τον πάρει.'],
        [5, 13, 30, 'ioanna.m@vetpal.net', 'Πάω για φαγητό, γυρνάω 14:30. Αν έρθει κάτι επείγον πάρτε με.'],
        [5, 16, 5, 'maria.p@vetpal.net', 'Ήρθε ο κούριερ με τα εμβόλια. Τα έβαλα στο ψυγείο και τα πέρασα στο απόθεμα.'],
        [5, 16, 6, 'owner', 'Τέλεια, ευχαριστώ.'],
        [5, 18, 40, 'maria.p@vetpal.net', 'Ο Άρης έφυγε με την ιδιοκτήτριά του. Κλείνω ταμείο.'],

        // ── Πριν από τέσσερις ημέρες ────────────────────────────────────
        [4, 8, 35, 'owner', 'Καλημέρα. Σήμερα έχουμε γεμάτο πρόγραμμα, 14 ραντεβού.'],
        [4, 8, 50, 'maria.p@vetpal.net', 'Καλημέρα! Ήδη δύο ακυρώσεις στον τηλεφωνητή, τις έβγαλα από το ημερολόγιο.'],
        [4, 9, 15, 'petros.s@vetpal.net', 'Κάποιος άφησε τον οξυγονοθάλαμο ανοιχτό χθες βράδυ. Ας προσέχουμε, αδειάζει η φιάλη.'],
        [4, 9, 16, 'ioanna.m@vetpal.net', 'Δικό μου λάθος, συγγνώμη. Δεν θα ξαναγίνει.'],
        [4, 10, 2, 'maria.p@vetpal.net', 'Τηλεφώνησε ο κύριος Αντωνίου για την Ήρα, ρωτάει αν ήρθαν τα αποτελέσματα.'],
        [4, 10, 10, 'petros.s@vetpal.net', 'Ήρθαν, τα κοιτάω τώρα. Θα τον πάρω εγώ σε λίγο.'],
        [4, 10, 45, 'petros.s@vetpal.net', 'Τον πήρα. Έρχεται Δευτέρα για επανέλεγχο, κλείσε του πρωί.'],
        [4, 10, 47, 'maria.p@vetpal.net', 'Του έκλεισα 09:30 Δευτέρα, αίθουσα 1.'],
        [4, 12, 25, 'ioanna.m@vetpal.net', 'Το ραντεβού των 11:00 άργησε μισή ώρα, είμαι πίσω στο πρόγραμμα.'],
        [4, 12, 26, 'maria.p@vetpal.net', 'Το ξέρω, μετακίνησα τα δύο επόμενα κατά 20 λεπτά.'],
        [4, 15, 40, 'owner', 'Παιδιά, θυμηθείτε να περνάτε τα υλικά που χρησιμοποιείτε στην επίσκεψη, αλλιώς δεν βγαίνει το απόθεμα.'],
        [4, 15, 42, 'petros.s@vetpal.net', 'Ναι, το ξέχασα δύο φορές αυτή την εβδομάδα. Τα πέρασα τώρα.'],
        [4, 19, 10, 'maria.p@vetpal.net', 'Καλό Σαββατοκύριακο σε όλους!'],

        // ── Πριν από τρεις ημέρες ───────────────────────────────────────
        [3, 10, 20, 'ioanna.m@vetpal.net', 'Είμαι εγώ σήμερα. Ήσυχα μέχρι στιγμής.'],
        [3, 12, 55, 'ioanna.m@vetpal.net', 'Ήρθε ένας σκύλος με τσίμπημα από σφήκα, πρησμένο μουσούδι. Του έκανα κορτιζόνη, τον κρατάω δύο ώρες.'],
        [3, 13, 2, 'owner', 'Ωραία. Αν δυσκολευτεί στην αναπνοή πάρε με αμέσως.'],
        [3, 15, 30, 'ioanna.m@vetpal.net', 'Έφυγε μια χαρά, το πρήξιμο υποχώρησε.'],

        // ── Πριν από δύο ημέρες ─────────────────────────────────────────
        [2, 8, 30, 'maria.p@vetpal.net', 'Καλημέρα! Ο κύριος Αντωνίου με την Ήρα είναι ήδη εδώ, ήρθε νωρίς.'],
        [2, 8, 32, 'petros.s@vetpal.net', 'Έρχομαι, πες του πέντε λεπτά.'],
        [2, 9, 40, 'maria.p@vetpal.net', 'Το κλουβί 3 είναι ελεύθερο;'],
        [2, 9, 41, 'ioanna.m@vetpal.net', 'Ναι, εγώ. Το κλουβί 3 είναι ελεύθερο, το καθάρισα το πρωί.'],
        [2, 9, 42, 'maria.p@vetpal.net', 'Ευχαριστώ, βάζω εκεί τον Όσκαρ για τη νοσηλεία.'],
        [2, 11, 15, 'owner', 'Ποιος κρατάει το βιβλίο ελεγχόμενων φαρμάκων αυτή την εβδομάδα;'],
        [2, 11, 18, 'petros.s@vetpal.net', 'Εγώ. Το ενημέρωσα μέχρι και χθες.'],
        [2, 13, 5, 'maria.p@vetpal.net', 'Τελείωσαν οι σύριγγες 2,5 ml. Να παραγγείλω;'],
        [2, 13, 6, 'owner', 'Ναι, πάρε και γάντια medium, κοντεύουν κι αυτά.'],
        [2, 13, 7, 'maria.p@vetpal.net', 'Έγινε, τα παρήγγειλα.'],
        [2, 16, 48, 'ioanna.m@vetpal.net', 'Η Λούνα ήρθε για το ετήσιο εμβόλιο αλλά έχει 39,8 πυρετό. Το αναβάλλω και την ξαναβλέπω σε τρεις μέρες.'],
        [2, 16, 50, 'owner', 'Σωστά. Βάλε υπενθύμιση να μην ξεχαστεί.'],
        [2, 16, 52, 'ioanna.m@vetpal.net', 'Την έβαλα.'],
        [2, 18, 20, 'maria.p@vetpal.net', 'Ο εκτυπωτής στη ρεσεψιόν δεν τραβάει χαρτί. Κόλλησε φύλλο, το έβγαλα, δουλεύει πάλι.'],

        // ── Χθες ─────────────────────────────────────────────────────
        [1, 8, 40, 'owner', 'Καλημέρα. Σήμερα θα λείψω το απόγευμα, έχω το συνέδριο.'],
        [1, 8, 45, 'maria.p@vetpal.net', 'Καλημέρα, καλή επιτυχία!'],
        [1, 9, 30, 'petros.s@vetpal.net', 'Ο Ρεξ είναι ακόμη στη νοσηλεία, τρώει κανονικά και η θερμοκρασία έπεσε στο 38,6.'],
        [1, 9, 32, 'owner', 'Πολύ καλά. Αν συνεχίσει έτσι, εξιτήριο αύριο.'],
        [1, 11, 40, 'maria.p@vetpal.net', 'Τηλεφώνησε κυρία για δεύτερη γνώμη σε ακτινογραφία από άλλο ιατρείο. Της είπα να φέρει τον δίσκο.'],
        [1, 11, 45, 'petros.s@vetpal.net', 'Ωραία, ανεβάζουμε τα DICOM στην καρτέλα και τα βλέπουμε στον viewer.'],
        [1, 14, 10, 'ioanna.m@vetpal.net', 'Πάω για φαγητό. Μαρία, μη μου κλείσεις τίποτα πριν τις 15:00.'],
        [1, 14, 11, 'maria.p@vetpal.net', 'Καθαρό μέχρι τις 15:00.'],
        [1, 17, 25, 'petros.s@vetpal.net', 'Δύο ιδιοκτήτες ζήτησαν ραντεβού από τη σελίδα τους. Τα βλέπω στα αιτήματα.'],
        [1, 17, 30, 'maria.p@vetpal.net', 'Το ένα το έκλεισα για Πέμπτη πρωί. Το άλλο περιμένει.'],

        // ── Σήμερα ───────────────────────────────────────────────────
        [0, 8, 25, 'maria.p@vetpal.net', 'Καλημέρα! Ξεκινάμε, τρία ραντεβού το πρωί και ο Ρεξ για εξιτήριο.'],
        [0, 8, 38, 'petros.s@vetpal.net', 'Καλημέρα. Τον βλέπω πρώτο και αν είναι καλά τον στέλνω σπίτι.'],
        [0, 9, 15, 'ioanna.m@vetpal.net', 'Καλημέρα σε όλους. Είμαι στην αίθουσα 2 σήμερα.'],
        [0, 9, 50, 'maria.p@vetpal.net', 'Θυμίζω ότι το μεσημέρι έρχεται ο αντιπρόσωπος για τα τροφές.'],
        [0, 10, 5, 'petros.s@vetpal.net', 'Ο Ρεξ πήρε εξιτήριο, πολύ καλά. Έγραψα τις οδηγίες στην καρτέλα του.'],
        [0, 10, 12, 'owner', 'Τέλεια. Να του στείλουμε και υπενθύμιση για επανέλεγχο σε δέκα μέρες.'],
    ];

    /** For the first user (the demo clinic). */
    public function run(ChatService $chat): void
    {
        $owner = User::findOrFail((int) User::query()->min('id'));
        Tenant::act((int) $owner->id, fn () => $this->seed($owner, $chat));
    }

    private function seed(User $owner, ChatService $chat): void
    {
        $people = $this->people($owner);
        // The room, emptied: a conversation is read as one thing, and a second
        // copy of this week threaded through it by the hour would be nonsense.
        $gone = Tenant::table('chat_messages')->delete();
        if ($gone > 0) {
            $this->command->info("Cleared {$gone} message(s).");
        }

        $today = CarbonImmutable::today();
        foreach (self::SAID as [$daysAgo, $hour, $minute, $who, $what]) {
            $when = $today->subDays($daysAgo)->setTime($hour, $minute);
            // The clock is moved to when it was said, so `now()` inside the
            // service stamps the row with the hour it belongs to.
            Carbon::setTestNow($when);
            $chat->send($people[$who], $what);
        }
        Carbon::setTestNow();

        $this->settle($owner, $people);
        $this->command->info(sprintf('Said %d thing(s) between %s and today, by %d people.',
            count(self::SAID), $today->subDays(5)->format('d/m'), count($people)));
    }

    /**
     * The voices: the owner, and the three colleagues — made if they are not
     * there, matched by address so this is run as often as you like.
     *
     * The password is random and nobody holds it. These accounts exist to be
     * **in** the clinic, not to be signed in as; whoever shows the demo signs
     * in as the owner and sees them as its people.
     *
     * @return array<string, User>
     */
    private function people(User $owner): array
    {
        $people = ['owner' => $owner];
        foreach (self::PEOPLE as [$email, $name]) {
            $person = User::where('email', $email)->first();
            if ($person === null) {
                $person = new User([
                    'name' => $name,
                    'email' => $email,
                    'password' => bin2hex(random_bytes(24)).'Aa1',
                    'locale' => $owner->locale,
                ]);
                $person->clinic_id = (int) $owner->id;
                $person->save();
                $this->command->info("Added {$name}.");
            }
            $people[$email] = $person;
        }

        return $people;
    }

    /**
     * Where everybody has got to: the colleagues have read the lot, and the
     * **owner** is left a few behind, so the demo opens with a figure on the
     * bar and something to clear by pressing it.
     *
     * @param  array<string, User>  $people
     */
    private function settle(User $owner, array $people): void
    {
        $ids = Tenant::table('chat_messages')->orderBy('id')->pluck('id')->all();
        if ($ids === []) {
            return;
        }
        $newest = (int) end($ids);
        foreach ($people as $key => $person) {
            if ($key !== 'owner') {
                DB::table('users')->where('id', $person->id)->update(['chat_seen_id' => $newest]);
            }
        }
        // Three behind, or the beginning of the room where it is shorter.
        $behind = $ids[max(0, count($ids) - 4)];
        DB::table('users')->where('id', $owner->id)->update(['chat_seen_id' => $behind]);
    }
}
