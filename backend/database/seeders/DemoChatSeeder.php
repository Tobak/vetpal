<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\ChatService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The demo clinic's own conversation [327][331][332]:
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
 * the hour would read as nonsense. Running it again gives the same week. The
 * likes go with the messages, the database cascading them off `chat_likes`.
 *
 * The hours are the point of it: every message is written through
 * `ChatService::send` with the clock moved to when it was said
 * (`Carbon::setTestNow`, which is what `now()` answers), so the rows carry
 * the day and the hour they belong to and the dock draws its day lines,
 * its run-ons and its times out of real data rather than out of a fixture.
 * Everything else the service does — the trim, the length, the author taken
 * from the signed-in row, the quote copied onto a reply, the like kept unique
 * by the database — happens here exactly as it does in the app.
 *
 * **The week shows the room's three answers**, because a demo that only has
 * plain messages in it shows two thirds of a blank wall:
 *
 * - a **plain message**, which is most of a corridor;
 * - a **reply** [331], where the `tag`/`reply` pair below names the message
 *   being answered — including one that answers across a day line, which is
 *   the case a quote exists for, and one whose quote is long enough to be cut
 *   at `ChatService::QUOTE_LENGTH` and drawn with an ellipsis;
 * - a **like** [332], «διαβάστηκε και εντάξει», on the half of what is said
 *   that needs no answer. They are spread so the dock has a 1, a 2 and a 3 to
 *   draw, and so some of what is on screen when the demo opens is liked by the
 *   **owner** — the one state that draws the heart filled rather than hollow.
 *
 * What is said is deliberately **corridor talk**: an owner who rang back, a
 * cage that is free, a late appointment, the courier. Nothing in here is a
 * clinical record, which is the line the whole feature is drawn along — the
 * visit and the patient's card are what a practice answers for.
 */
class DemoChatSeeder extends Seeder
{
    /**
     * The people who talk, by the handle `SAID` calls them: [email, name,
     * what they do here]. The handle is this file's own shorthand and is
     * stored nowhere — the room knows a person by their account.
     */
    private const PEOPLE = [
        'maria' => ['maria.p@vetpal.net', 'Μαρία Παπαδοπούλου', 'reception'],
        'petros' => ['petros.s@vetpal.net', 'Δρ. Πέτρος Σαββίδης', 'vet'],
        'ioanna' => ['ioanna.m@vetpal.net', 'Δρ. Ιωάννα Μελετίου', 'vet'],
    ];

    /**
     * The week, as [days ago, hour, minute, who, what] and, where there is
     * more to it, a sixth element:
     *
     * - `tag`    — a name for this message, so a later one can answer it.
     *              The name is this file's; nothing is stored under it.
     * - `reply`  — the `tag` of the message this one answers. It must be one
     *              already said (`seed` refuses a name it has not seen, a
     *              reply quietly dropped being a seeder that lies).
     * - `likes`  — the handles of whoever liked it, in the order they did.
     *
     * `who` is 'owner' for the account holder and a handle above for a
     * colleague.
     *
     * Read down a day and it is a morning in a practice: who is in, what is
     * late, which cage is free, what the courier brought. The last few are
     * left unread for the owner (see `seed`), so the bar's figure has
     * something in it the first time the demo is opened.
     */
    private const SAID = [
        // ── Πριν από πέντε ημέρες ───────────────────────────────────────
        [5, 8, 42, 'maria', 'Καλημέρα σε όλους! Άνοιξα, ο καφές είναι έτοιμος.', ['likes' => ['owner', 'petros', 'ioanna']]],
        [5, 8, 44, 'owner', 'Καλημέρα Μαρία. Έρχομαι σε δέκα λεπτά, έχει κίνηση στη Μεσογείων.'],
        [5, 9, 5, 'petros', 'Καλημέρα. Ξεκινάω με τη στείρωση του Άρη, θα είμαι στο χειρουργείο ως τις 10.', ['tag' => 'surgery']],
        [5, 9, 6, 'maria', 'Ελήφθη, δεν σου κλείνω τίποτα μέχρι τις 10:30.', ['reply' => 'surgery', 'likes' => ['petros']]],
        [5, 9, 48, 'ioanna', 'Ήρθε η κυρία με τον Σνούπι χωρίς ραντεβού, λέει ότι κουτσαίνει από χθες. Τον παίρνω εγώ.', ['tag' => 'snoopy']],
        [5, 9, 50, 'maria', 'Ωραία, του ανοίγω επίσκεψη.', ['reply' => 'snoopy']],
        [5, 11, 12, 'petros', 'Ο Άρης ξύπνησε, όλα καλά. Τον βάζω στο Κλουβί 2 να συνέλθει.', ['tag' => 'aris-awake', 'likes' => ['owner', 'maria']]],
        [5, 11, 13, 'owner', 'Μπράβο. Να πάρουμε την ιδιοκτήτρια να μην αγχώνεται.', ['reply' => 'aris-awake']],
        [5, 11, 20, 'maria', 'Την πήρα, θα περάσει στις 6 να τον πάρει.', ['likes' => ['owner', 'petros']]],
        [5, 13, 30, 'ioanna', 'Πάω για φαγητό, γυρνάω 14:30. Αν έρθει κάτι επείγον πάρτε με.'],
        [5, 16, 5, 'maria', 'Ήρθε ο κούριερ με τα εμβόλια. Τα έβαλα στο ψυγείο και τα πέρασα στο απόθεμα.', ['tag' => 'vaccines', 'likes' => ['owner', 'ioanna']]],
        [5, 16, 6, 'owner', 'Τέλεια, ευχαριστώ.', ['reply' => 'vaccines']],
        [5, 18, 40, 'maria', 'Ο Άρης έφυγε με την ιδιοκτήτριά του. Κλείνω ταμείο.', ['likes' => ['petros']]],

        // ── Πριν από τέσσερις ημέρες ────────────────────────────────────
        [4, 8, 35, 'owner', 'Καλημέρα. Σήμερα έχουμε γεμάτο πρόγραμμα, 14 ραντεβού.'],
        [4, 8, 50, 'maria', 'Καλημέρα! Ήδη δύο ακυρώσεις στον τηλεφωνητή, τις έβγαλα από το ημερολόγιο.', ['likes' => ['owner']]],
        [4, 9, 15, 'petros', 'Κάποιος άφησε τον οξυγονοθάλαμο ανοιχτό χθες βράδυ. Ας προσέχουμε, αδειάζει η φιάλη.', ['tag' => 'oxygen']],
        [4, 9, 16, 'ioanna', 'Δικό μου λάθος, συγγνώμη. Δεν θα ξαναγίνει.', ['reply' => 'oxygen', 'likes' => ['petros']]],
        [4, 10, 2, 'maria', 'Τηλεφώνησε ο κύριος Αντωνίου για την Ήρα, ρωτάει αν ήρθαν τα αποτελέσματα.', ['tag' => 'ira-results']],
        [4, 10, 10, 'petros', 'Ήρθαν, τα κοιτάω τώρα. Θα τον πάρω εγώ σε λίγο.', ['reply' => 'ira-results']],
        [4, 10, 45, 'petros', 'Τον πήρα. Έρχεται Δευτέρα για επανέλεγχο, κλείσε του πρωί.', ['tag' => 'ira-monday']],
        [4, 10, 47, 'maria', 'Του έκλεισα 09:30 Δευτέρα, αίθουσα 1.', ['reply' => 'ira-monday', 'likes' => ['petros', 'owner']]],
        [4, 12, 25, 'ioanna', 'Το ραντεβού των 11:00 άργησε μισή ώρα, είμαι πίσω στο πρόγραμμα.', ['tag' => 'running-late']],
        [4, 12, 26, 'maria', 'Το ξέρω, μετακίνησα τα δύο επόμενα κατά 20 λεπτά.', ['reply' => 'running-late', 'likes' => ['ioanna']]],
        [4, 15, 40, 'owner', 'Παιδιά, θυμηθείτε να περνάτε τα υλικά που χρησιμοποιείτε στην επίσκεψη, αλλιώς δεν βγαίνει το απόθεμα.', ['tag' => 'stock-reminder', 'likes' => ['maria', 'ioanna']]],
        [4, 15, 42, 'petros', 'Ναι, το ξέχασα δύο φορές αυτή την εβδομάδα. Τα πέρασα τώρα.', ['reply' => 'stock-reminder']],
        [4, 19, 10, 'maria', 'Καλό Σαββατοκύριακο σε όλους!', ['likes' => ['owner', 'petros', 'ioanna']]],

        // ── Πριν από τρεις ημέρες ───────────────────────────────────────
        [3, 10, 20, 'ioanna', 'Είμαι εγώ σήμερα. Ήσυχα μέχρι στιγμής.'],
        [3, 12, 55, 'ioanna', 'Ήρθε ένας σκύλος με τσίμπημα από σφήκα, πρησμένο μουσούδι. Του έκανα κορτιζόνη, τον κρατάω δύο ώρες.', ['tag' => 'wasp']],
        [3, 13, 2, 'owner', 'Ωραία. Αν δυσκολευτεί στην αναπνοή πάρε με αμέσως.', ['reply' => 'wasp']],
        [3, 15, 30, 'ioanna', 'Έφυγε μια χαρά, το πρήξιμο υποχώρησε.', ['likes' => ['owner', 'maria']]],

        // ── Πριν από δύο ημέρες ─────────────────────────────────────────
        [2, 8, 30, 'maria', 'Καλημέρα! Ο κύριος Αντωνίου με την Ήρα είναι ήδη εδώ, ήρθε νωρίς.', ['tag' => 'ira-early']],
        [2, 8, 32, 'petros', 'Έρχομαι, πες του πέντε λεπτά.', ['reply' => 'ira-early']],
        [2, 9, 40, 'maria', 'Το κλουβί 3 είναι ελεύθερο;', ['tag' => 'cage-3']],
        // The quote earns itself here: three things are going on and «ναι» on
        // its own would answer whichever of them the reader guessed.
        [2, 9, 41, 'ioanna', 'Ναι, το καθάρισα το πρωί.', ['reply' => 'cage-3', 'likes' => ['maria']]],
        [2, 9, 42, 'maria', 'Ευχαριστώ, βάζω εκεί τον Όσκαρ για τη νοσηλεία.', ['likes' => ['ioanna']]],
        [2, 11, 15, 'owner', 'Ποιος κρατάει το βιβλίο ελεγχόμενων φαρμάκων αυτή την εβδομάδα;', ['tag' => 'drug-book']],
        [2, 11, 18, 'petros', 'Εγώ. Το ενημέρωσα μέχρι και χθες.', ['reply' => 'drug-book', 'likes' => ['owner']]],
        [2, 13, 5, 'maria', 'Τελείωσαν οι σύριγγες 2,5 ml. Να παραγγείλω;', ['tag' => 'syringes']],
        [2, 13, 6, 'owner', 'Ναι, πάρε και γάντια medium, κοντεύουν κι αυτά.', ['reply' => 'syringes']],
        [2, 13, 7, 'maria', 'Έγινε, τα παρήγγειλα.', ['likes' => ['owner']]],
        [2, 16, 48, 'ioanna', 'Η Λούνα ήρθε για το ετήσιο εμβόλιο αλλά έχει 39,8 πυρετό. Το αναβάλλω και την ξαναβλέπω σε τρεις μέρες.', ['tag' => 'luna']],
        [2, 16, 50, 'owner', 'Σωστά. Βάλε υπενθύμιση να μην ξεχαστεί.', ['reply' => 'luna']],
        [2, 16, 52, 'ioanna', 'Την έβαλα.', ['likes' => ['owner']]],
        [2, 18, 20, 'maria', 'Ο εκτυπωτής στη ρεσεψιόν δεν τραβάει χαρτί. Κόλλησε φύλλο, το έβγαλα, δουλεύει πάλι.', ['likes' => ['petros']]],

        // ── Χθες ─────────────────────────────────────────────────────
        [1, 8, 40, 'owner', 'Καλημέρα. Σήμερα θα λείψω το απόγευμα, έχω το συνέδριο.', ['tag' => 'conference']],
        [1, 8, 45, 'maria', 'Καλημέρα, καλή επιτυχία!', ['reply' => 'conference', 'likes' => ['owner', 'petros', 'ioanna']]],
        // Long on purpose: the quote beneath it is cut at QUOTE_LENGTH, so the
        // demo shows what a reply to a handover note actually looks like.
        [1, 9, 30, 'petros', 'Ο Ρεξ είναι ακόμη στη νοσηλεία. Τρώει κανονικά, η θερμοκρασία έπεσε στο 38,6 και τα ούρα είναι καθαρά. Του μείωσα τον ορό στο μισό και συνεχίζω την αντιβίωση ως το πρωί, οπότε αύριο ξανακοιτάμε αν μπορεί να πάει σπίτι.', ['tag' => 'rex-overnight', 'likes' => ['owner', 'ioanna']]],
        [1, 9, 32, 'owner', 'Πολύ καλά. Αν συνεχίσει έτσι, εξιτήριο αύριο.', ['reply' => 'rex-overnight']],
        [1, 11, 40, 'maria', 'Τηλεφώνησε κυρία για δεύτερη γνώμη σε ακτινογραφία από άλλο ιατρείο. Της είπα να φέρει τον δίσκο.', ['tag' => 'second-opinion']],
        [1, 11, 45, 'petros', 'Ωραία, ανεβάζουμε τα DICOM στην καρτέλα και τα βλέπουμε στον viewer.', ['reply' => 'second-opinion', 'likes' => ['maria']]],
        [1, 14, 10, 'ioanna', 'Πάω για φαγητό. Μαρία, μη μου κλείσεις τίποτα πριν τις 15:00.', ['tag' => 'lunch']],
        [1, 14, 11, 'maria', 'Καθαρό μέχρι τις 15:00.', ['reply' => 'lunch', 'likes' => ['ioanna']]],
        [1, 17, 25, 'petros', 'Δύο ιδιοκτήτες ζήτησαν ραντεβού από τη σελίδα τους. Τα βλέπω στα αιτήματα.'],
        [1, 17, 30, 'maria', 'Το ένα το έκλεισα για Πέμπτη πρωί. Το άλλο περιμένει.', ['tag' => 'pending-request']],

        // ── Σήμερα ───────────────────────────────────────────────────
        [0, 8, 25, 'maria', 'Καλημέρα! Ξεκινάμε, τρία ραντεβού το πρωί και ο Ρεξ για εξιτήριο.', ['tag' => 'morning', 'likes' => ['owner', 'petros']]],
        [0, 8, 38, 'petros', 'Καλημέρα. Τον βλέπω πρώτο και αν είναι καλά τον στέλνω σπίτι.', ['reply' => 'morning']],
        [0, 9, 15, 'ioanna', 'Καλημέρα σε όλους. Είμαι στην αίθουσα 2 σήμερα.', ['likes' => ['maria']]],
        [0, 9, 50, 'maria', 'Θυμίζω ότι το μεσημέρι έρχεται ο αντιπρόσωπος για τις τροφές.', ['likes' => ['owner']]],
        [0, 10, 5, 'petros', 'Ο Ρεξ πήρε εξιτήριο, πολύ καλά. Έγραψα τις οδηγίες στην καρτέλα του.', ['tag' => 'rex-home', 'likes' => ['owner', 'maria', 'ioanna']]],
        [0, 10, 12, 'owner', 'Τέλεια. Να του στείλουμε και υπενθύμιση για επανέλεγχο σε δέκα μέρες.', ['reply' => 'rex-home']],
        // Answered a day later: the quote is the whole reason this reads as an
        // answer at all, the message it belongs to being yesterday's.
        [0, 10, 30, 'maria', 'Η υπενθύμιση μπήκε. Το δεύτερο αίτημα από τη σελίδα το κλείνω Παρασκευή απόγευμα;', ['tag' => 'friday', 'reply' => 'pending-request', 'likes' => ['petros']]],
        [0, 10, 34, 'petros', 'Παρασκευή είμαι εδώ όλο το απόγευμα, βάλ’ το.', ['reply' => 'friday']],
        [0, 11, 5, 'ioanna', 'Έφυγα για δύο επισκέψεις στο σπίτι, γυρνάω κατά τη μία.'],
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
        // The likes go with it — `chat_likes.message_id` cascades.
        $gone = Tenant::table('chat_messages')->delete();
        if ($gone > 0) {
            $this->command->info("Cleared {$gone} message(s).");
        }

        $today = CarbonImmutable::today();
        /** @var array<string, int> $said what each `tag` turned out to be */
        $said = [];
        $replies = 0;
        $likes = 0;
        foreach (self::SAID as $line) {
            [$daysAgo, $hour, $minute, $who, $what] = $line;
            $extra = $line[5] ?? [];
            $when = $today->subDays($daysAgo)->setTime($hour, $minute);
            // The clock is moved to when it was said, so `now()` inside the
            // service stamps the row with the hour it belongs to.
            Carbon::setTestNow($when);
            $message = $chat->send($people[$who], $what, $this->answered($extra, $said));
            if (isset($extra['tag'])) {
                $said[$extra['tag']] = (int) $message->id;
            }
            if (isset($extra['reply'])) {
                $replies++;
            }
            // A like is given a minute or two after the message, so the room
            // reads in an order a person could have pressed it in.
            foreach ($extra['likes'] ?? [] as $i => $liker) {
                Carbon::setTestNow($when->addMinutes($i + 1));
                $chat->setLike($people[$liker], (int) $message->id, true);
                $likes++;
            }
        }
        Carbon::setTestNow();

        $this->settle($owner, $people);
        $this->command->info(sprintf('Said %d thing(s) between %s and today, by %d people: %d reply(ies) and %d like(s).',
            count(self::SAID), $today->subDays(5)->format('d/m'), count($people), $replies, $likes));
    }

    /**
     * The id of the message a line answers [331], or null where it answers
     * nothing in particular.
     *
     * A `reply` naming a `tag` that has not been said is the seeder's own
     * mistake and stops it: the service would drop the quote and send an
     * ordinary message (which is right for a browser, the id there being
     * somebody's guess), and the week would then quietly read as one thing
     * while this file said another.
     *
     * @param  array<string, mixed>  $extra
     * @param  array<string, int>  $said
     */
    private function answered(array $extra, array $said): ?int
    {
        if (! isset($extra['reply'])) {
            return null;
        }
        $tag = (string) $extra['reply'];
        if (! isset($said[$tag])) {
            throw new RuntimeException("DemoChatSeeder: a reply names «{$tag}», which nothing said yet.");
        }

        return $said[$tag];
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
        foreach (self::PEOPLE as $handle => [$email, $name]) {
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
            $people[$handle] = $person;
        }

        return $people;
    }

    /**
     * Where everybody has got to: the colleagues have read the lot, and the
     * **owner** is left a few behind, so the demo opens with a figure on the
     * bar and something to clear by pressing it.
     *
     * The week ends on three messages of the colleagues' on purpose, so what
     * is unread is somebody else's — an owner cannot be behind on what they
     * said themselves.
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
