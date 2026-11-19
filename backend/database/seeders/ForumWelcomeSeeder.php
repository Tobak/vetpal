<?php

namespace Database\Seeders;

use App\Models\User;
use App\Repositories\ForumRepository;
use App\Services\ForumService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The administrator's welcome, in every language of the forum [338]:
 *
 *   php artisan db:seed --class=ForumWelcomeSeeder --force
 *
 * One post in the **Welcome** board of each of the four forums [335] — Greek,
 * English, Spanish, Italian — written by the platform's administrator, so it
 * is signed as VetPal's own (`staff`) like anything an administrator writes.
 * It goes through `ForumService::write`, so the lengths, the signing and the
 * language are exactly what the forum's own form would have given it.
 *
 * **Run it as often as you like**: a language that already has its welcome
 * (the same title, in that board, by one of ours) is left alone, so a second
 * run writes nothing and a welcome deleted from one forum is written back
 * into that one only.
 *
 * The administrator is the account `ADMIN_EMAIL` names, or else the first one
 * marked as an administrator; with neither it stops rather than signing the
 * welcome with somebody else's name.
 */
class ForumWelcomeSeeder extends Seeder
{
    /** [title, body] per language. Plain text: what is here is what is drawn. */
    public const WELCOME = [
        'el' => [
            'Καλώς ήρθατε στο φόρουμ του VetPal',
            "Καλώς ήρθατε!\n\n"
            ."Αυτό είναι το φόρουμ των κτηνιατρείων που χρησιμοποιούν το VetPal: ένας χώρος για να μιλάμε μεταξύ μας, να ρωτάμε, να μοιραζόμαστε ό,τι δουλεύει στην πράξη και να λέμε τι θα θέλαμε να κάνει το πρόγραμμα στη συνέχεια.\n\n"
            ."Θα βρείτε πέντε ενότητες:\n"
            ."• Καλώς ήρθατε — συστηθείτε και πείτε μας πού βρίσκεται το κτηνιατρείο σας.\n"
            ."• Χρήση του VetPal — πώς γίνεται κάτι, και τι κάνετε όταν κάτι δεν δουλεύει.\n"
            ."• Μεταξύ κτηνιατρείων — πώς οργανώνετε τη μέρα, το απόθεμα, τις υπενθυμίσεις.\n"
            ."• Όλα τα υπόλοιπα — ό,τι δεν ταιριάζει αλλού.\n"
            ."• Ιδέες και αιτήματα — γράψτε μια ιδέα και ψηφίστε όσες θέλετε. Όσες έχουν τις περισσότερες ψήφους ανεβαίνουν πρώτες, και αυτή τη λίστα διαβάζουμε όταν αποφασίζουμε τι θα φτιάξουμε.\n\n"
            ."Λίγα πράγματα που καλό είναι να ξέρετε:\n"
            ."• Ό,τι γράφετε το διαβάζουν όλα τα κτηνιατρεία του VetPal, με το όνομά σας και το όνομα του κτηνιατρείου σας.\n"
            ."• Μη γράφετε για ιδιοκτήτη ή ζώο κάτι από το οποίο φαίνεται ποιος είναι. Το φόρουμ δεν είναι μέρος των αρχείων σας.\n"
            ."• Κάθε γλώσσα έχει το δικό της φόρουμ· αλλάζετε με την επιλογή γλώσσας πάνω δεξιά.\n"
            ."• Για κάτι που αφορά μόνο τον λογαριασμό σας, γράψτε μας από τη Βοήθεια & σχόλια.\n\n"
            ."Χαιρόμαστε που είστε εδώ.\n"
            .'Η ομάδα του VetPal',
        ],
        'en' => [
            'Welcome to the VetPal forum',
            "Welcome!\n\n"
            ."This is the forum of the practices that use VetPal: a place to talk to each other, to ask, to share what works in practice, and to say what you would like VetPal to do next.\n\n"
            ."There are five boards:\n"
            ."• Welcome — introduce yourself and tell us where your practice is.\n"
            ."• Using VetPal — how something is done, and what to do when something is not working.\n"
            ."• Between practices — how you run the day, the stock, the reminders.\n"
            ."• Everything else — whatever fits none of the others.\n"
            ."• Ideas and requests — write an idea and vote for the ones you want. The most voted come first, and that list is what we read when we decide what to build.\n\n"
            ."A few things worth knowing:\n"
            ."• Everything you write is read by every practice on VetPal, under your name and your practice’s name.\n"
            ."• Write nothing about an owner or an animal that could say whose it is. The forum is not part of your records.\n"
            ."• Each language has a forum of its own; switch with the language selector at the top right.\n"
            ."• For anything about your own account only, write to us from Help & feedback.\n\n"
            ."We are glad you are here.\n"
            .'The VetPal team',
        ],
        'es' => [
            'Bienvenidos al foro de VetPal',
            "¡Bienvenidos!\n\n"
            ."Este es el foro de las clínicas que usan VetPal: un lugar para hablar entre nosotros, preguntar, compartir lo que funciona en la práctica y decir qué le gustaría que hiciera VetPal a continuación.\n\n"
            ."Encontrará cinco secciones:\n"
            ."• Bienvenida — preséntese y cuéntenos dónde está su clínica.\n"
            ."• Uso de VetPal — cómo se hace algo, y qué hacer cuando algo no funciona.\n"
            ."• Entre clínicas — cómo organiza el día, las existencias, los recordatorios.\n"
            ."• Todo lo demás — lo que no encaja en ninguna otra.\n"
            ."• Ideas y peticiones — escriba una idea y vote por las que quiera. Las más votadas aparecen primero, y esa lista es la que leemos cuando decidimos qué construir.\n\n"
            ."Algunas cosas que conviene saber:\n"
            ."• Todo lo que escribe lo leen todas las clínicas de VetPal, con su nombre y el de su clínica.\n"
            ."• No escriba sobre un propietario o un animal nada que permita saber de quién se trata. El foro no forma parte de sus registros.\n"
            ."• Cada idioma tiene su propio foro; cambie con el selector de idioma, arriba a la derecha.\n"
            ."• Para algo que afecte solo a su cuenta, escríbanos desde Ayuda y comentarios.\n\n"
            ."Nos alegra que esté aquí.\n"
            .'El equipo de VetPal',
        ],
        'it' => [
            'Benvenuti nel forum di VetPal',
            "Benvenuti!\n\n"
            ."Questo è il forum degli ambulatori che usano VetPal: un posto per parlare tra noi, fare domande, condividere ciò che funziona nella pratica e dire che cosa vorreste che VetPal facesse in futuro.\n\n"
            ."Troverà cinque sezioni:\n"
            ."• Benvenuti — si presenti e ci dica dove si trova il suo ambulatorio.\n"
            ."• Usare VetPal — come si fa una cosa, e che cosa fare quando qualcosa non funziona.\n"
            ."• Tra ambulatori — come organizza la giornata, il magazzino, i promemoria.\n"
            ."• Tutto il resto — ciò che non rientra in nessuna delle altre.\n"
            ."• Idee e richieste — scriva un’idea e voti quelle che desidera. Le più votate compaiono per prime, ed è quell’elenco che leggiamo quando decidiamo che cosa realizzare.\n\n"
            ."Alcune cose utili da sapere:\n"
            ."• Tutto ciò che scrive viene letto da tutti gli ambulatori di VetPal, con il suo nome e quello del suo ambulatorio.\n"
            ."• Non scriva di un proprietario o di un animale nulla che permetta di capire di chi si tratta. Il forum non fa parte delle sue cartelle.\n"
            ."• Ogni lingua ha il suo forum; si cambia con il selettore della lingua in alto a destra.\n"
            ."• Per qualcosa che riguarda solo il suo account, ci scriva da Aiuto e suggerimenti.\n\n"
            ."Siamo contenti che sia qui.\n"
            .'Il team di VetPal',
        ],
    ];

    public function run(ForumService $forum, ForumRepository $posts): void
    {
        $admin = $this->administrator();
        $written = 0;
        foreach (self::WELCOME as $lang => [$title, $body]) {
            if ($posts->hasStaffPost('welcome', $lang, $title)) {
                continue;
            }
            $forum->write($admin, 'welcome', $lang, $title, $body);
            $written++;
        }
        $this->command->info(sprintf('Welcomed in %d language(s); %d already had theirs. Written by %s.',
            $written, count(self::WELCOME) - $written, $admin->email));
    }

    private function administrator(): User
    {
        $named = User::where('email', config('app.admin_email'))->where('is_admin', true)->first();

        return $named
            ?? User::where('is_admin', true)->orderBy('id')->first()
            ?? throw new RuntimeException('ForumWelcomeSeeder: there is no administrator to sign the welcome.');
    }
}
