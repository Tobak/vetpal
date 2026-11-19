<?php

namespace Database\Seeders;

use App\Repositories\ForumRepository;
use App\Services\ForumService;
use Database\Seeders\Concerns\WritesStaffPosts;
use Illuminate\Database\Seeder;

/**
 * How the most important things are done, in every language of the forum:
 *
 *   php artisan db:seed --class=ForumHowToSeeder --force
 *
 * Five posts in the **Using VetPal** board (`usage`, «How something is done,
 * and what to do when it is not working») of each of the four forums [335] —
 * Greek, English, Spanish, Italian — written by the platform's administrator,
 * so they are signed as VetPal's own (`staff`) like anything an administrator
 * writes.
 *
 * The five are the day's own order: the owner and the animal go in, the hour
 * is booked, the visit is written up, the next one is remembered and the
 * owner told, and anything is found again. They are the short version: the
 * words are the guide's own (`frontend/src/app/core/how-to.ts`, drawn at
 * More ▸ How to), so a label named here is the label on the screen in that
 * language, and each post ends by pointing at the section it came from.
 *
 * **Run it as often as you like**: see `Concerns\WritesStaffPosts` — a post
 * whose title is already in that board and language is left alone, so a
 * second run writes nothing.
 */
class ForumHowToSeeder extends Seeder
{
    use WritesStaffPosts;

    /** The board they go in: «Using VetPal». */
    public const BOARD = 'usage';

    /**
     * [title, body] per language, in reading order. Plain text: what is here
     * is what is drawn (`white-space: pre-wrap`), so nothing is marked up.
     *
     * @var array<string, array<int, array{0: string, 1: string}>>
     */
    public const GUIDES = [
        'el' => [
            [
                'Προσθήκη ιδιοκτήτη και του ζώου του',
                "Κάθε ασθενής ανήκει σε έναν ιδιοκτήτη, οπότε πρώτα μπαίνει ο ιδιοκτήτης.\n\n"
                ."1. Ιδιοκτήτες στο μενού, μετά + Νέα εγγραφή: υποχρεωτικό είναι μόνο το όνομα, και το τηλέφωνο, το email, το ΑΦΜ και η διεύθυνση είναι στην ίδια καρτέλα.\n"
                ."2. Αποθήκευση, και μετά + Προσθήκη στους Ασθενείς της καρτέλας του ιδιοκτήτη — ο ιδιοκτήτης συμπληρώνεται μόνος του.\n"
                ."3. Δώστε στο ζώο όνομα, είδος και φυλή (προσφέρονται μόνο οι φυλές εκείνου του είδους), ημερομηνία γέννησης, φύλο και microchip.\n"
                ."4. Αποθήκευση. Η καρτέλα κρατά πλέον όλα όσα αφορούν το ζώο, σε ενότητες που ανοίγετε με ένα κλικ στον τίτλο τους: Στοιχεία, Υγεία, Στοιχεία μητρώου, Αρχεία, Ραντεβού, Ιατρικό ιστορικό, Υπενθυμίσεις και Φαρμακευτική αγωγή, η καθεμιά με το πόσα έχει.\n\n"
                ."Δεύτερο ζώο του ίδιου ιδιοκτήτη είναι πάλι + Προσθήκη, ποτέ δεύτερος ιδιοκτήτης: έτσι ένα τηλέφωνο, μια διεύθυνση και ένα ιστορικό κρατούν όλη την οικογένεια.\n\n"
                ."Έρχεστε από άλλο πρόγραμμα; Μην πληκτρολογήσετε τα παλιά — η Εισαγωγή φέρνει πελάτες και ζώα από εκείνο, ή από Excel.\n\n"
                .'Τα ίδια με εικόνες: Περισσότερα ▸ Οδηγίες ▸ Ιδιοκτήτες και ασθενείς.',
            ],
            [
                'Κλείσιμο ραντεβού, και μετακίνησή του',
                "Η εβδομάδα είναι στο Ημερολόγιο, και μια κράτηση θέλει ένα κλικ μέσα του.\n\n"
                ."1. Ανοίξτε το Ημερολόγιο. Τα ‹ Σήμερα › ή το πεδίο ημερομηνίας αλλάζουν εβδομάδα, και η λίστα κτηνιάτρων δείχνει έναν μόνο. Δίπλα είναι η Εβδομάδα και η Ημέρα — σε κινητό ανοίγει από μόνη της η ημέρα.\n"
                ."2. Κάντε κλικ στο κενό διάστημα που θέλετε: ανοίγει ένα μικρό πλαίσιο για εκείνη την ημέρα και ώρα. Επιλέξτε τον ασθενή (ο ιδιοκτήτης και το τηλέφωνό του φαίνονται από κάτω), γράψτε την αιτία, διαλέξτε κτηνίατρο και αίθουσα και πατήστε Κράτηση. Το ημερολόγιο μένει εκεί που είναι και το ραντεβού εμφανίζεται μέσα του.\n"
                ."3. Κρατά μισή ώρα, εκτός αν δώσετε ώρα λήξης. Το Περισσότερα στοιχεία… ανοίγει την πλήρη καρτέλα με όσα έχετε ήδη γράψει.\n"
                ."4. Σύρετε ένα προγραμματισμένο ραντεβού για να το μετακινήσετε, και την κάτω άκρη του για να αλλάξετε τη διάρκεια. Κρατήστε το στην άκρη της εβδομάδας και το ημερολόγιο προχωρά μία εβδομάδα τη φορά.\n"
                ."5. Κλικ πάνω του αλλάζει την κατάσταση: Ολοκληρώθηκε, Ακυρώθηκε, Δεν προσήλθε.\n\n"
                ."Επιτρέπεται και ώρα που έχει περάσει — αφήνοντας ένα ραντεβού στο χθες διορθώνετε αυτό που πραγματικά έγινε, και για ώρα που πέρασε δεν στέλνεται τίποτα στον ιδιοκτήτη.\n\n"
                ."Διαγράφεται μόνο προγραμματισμένο ραντεβού: ό,τι έγινε με την ώρα μένει ως αρχείο του ιατρείου.\n\n"
                .'Τα ίδια με εικόνες: Περισσότερα ▸ Οδηγίες ▸ Ραντεβού και ημερολόγιο.',
            ],
            [
                'Καταγραφή επίσκεψης, και των υλικών της',
                "Η επίσκεψη είναι το ιατρικό αρχείο, και είναι επίσης αυτό που βγάζει τα υλικά από το απόθεμα.\n\n"
                ."1. Στην καρτέλα του ασθενή, στο Ιατρικό ιστορικό, πατήστε + Προσθήκη. Από τη σελίδα ενός ραντεβού η επίσκεψη συνδέεται και με εκείνο.\n"
                ."2. Συμπληρώστε ημερομηνία, το βάρος σε kg αν ζυγίσατε το ζώο, ενόχληση, διάγνωση, θεραπεία και σημειώσεις.\n"
                ."3. Στα Υλικά που χρησιμοποιήθηκαν πατήστε + Προσθήκη υλικού: υλικό, παρτίδα (εμφανίζονται μόνο του συγκεκριμένου υλικού) και ποσότητα.\n"
                ."4. Αποθήκευση. Η επίσκεψη και τα υλικά αποθηκεύονται μαζί: αν μια γραμμή απορριφθεί — ληγμένη παρτίδα, για παράδειγμα — δεν αποθηκεύεται τίποτα και σας λέει ποια γραμμή και γιατί.\n\n"
                ."Ο αριθμός παρτίδας μένει στην επίσκεψη, που είναι ό,τι χρειάζεστε για ένα διαβατήριο και για μια ανάκληση. Αν αφαιρέσετε μια γραμμή υλικού και αποθηκεύσετε, η ποσότητα επιστρέφει στο απόθεμα.\n\n"
                ."Ζυγίζετε κάθε φορά: το Διάγραμμα βάρους, στον τίτλο του Ιατρικού ιστορικού, σχεδιάζει τα βάρη στον χρόνο και κατεβαίνει ως εικόνα, για εκτύπωση ή για επισύναψη.\n\n"
                .'Τα ίδια με εικόνες: Περισσότερα ▸ Οδηγίες ▸ Επισκέψεις και υλικά που χρησιμοποιήθηκαν.',
            ],
            [
                'Υπενθυμίσεις, και ενημέρωση του ιδιοκτήτη',
                "Η υπενθύμιση είναι ο τρόπος να γυρίσει ένα εμβόλιο σε εσάς έναν χρόνο μετά.\n\n"
                ."1. Υπενθυμίσεις ▸ + Νέα εγγραφή (ή + Προσθήκη στην καρτέλα του ασθενή). Επιλέξτε ασθενή, τίτλο και πρώτη ημερομηνία — και κτηνίατρο, αν η υπενθύμιση είναι δική του.\n"
                ."2. Για ετήσιο εμβόλιο ορίστε κάθε πόσο επαναλαμβάνεται (ημέρες, μήνες, έτη) και, αν θέλετε, πόσες φορές ή ημερομηνία λήξης.\n"
                ."3. Αποθήκευση. Κάθε ημερομηνία εμφανίζεται στον πίνακα ελέγχου 7 ημέρες πριν, κόκκινη την ίδια μέρα και κεχριμπαρένια μέσα σε δύο.\n"
                ."4. Στον πίνακα ελέγχου κάθε ειδοποίηση και κάθε επόμενο ραντεβού έχουν ένα κουμπί SMS και ένα email: ένα πάτημα ενημερώνει εκείνον τον ιδιοκτήτη γι’ αυτό και μόνο. Μόλις ενημερωθεί, το κουμπί γίνεται ✓ με το Ξανά δίπλα, ώστε να μη φύγει τίποτα δεύτερη φορά κατά λάθος.\n"
                ."5. Η Ενημέρωση ιδιοκτητών, στην κορυφή του πίνακα ελέγχου, γράφει σε όλους μαζί — τα ραντεβού της ημέρας που βλέπετε και της επόμενης, και οι υπενθυμίσεις των επόμενων 7 ημερών. Το κουμπί λέει πόσα μηνύματα είναι, πριν το πατήσετε.\n\n"
                ."Μια διεύθυνση email ισχύει μόνο αφότου την επιβεβαιώσει ο ιδιοκτήτης: μόλις την καταχωρίσετε, του στέλνεται σύνδεσμος μιας χρήσης, και όσο δεν τον πατά, το κουμπί email είναι ανενεργό και λέει γιατί. Σε ιδιοκτήτη χωρίς κινητό δεν εμφανίζεται καθόλου κουμπί SMS.\n\n"
                .'Τα ίδια με εικόνες: Περισσότερα ▸ Οδηγίες ▸ Υπενθυμίσεις, και Ενημέρωση ιδιοκτητών.',
            ],
            [
                'Να βρίσκετε τα πάντα από ένα πλαίσιο',
                "Ένα πλαίσιο αναζητά σε όλο το ιατρείο, χωρίς να χρειάζεται να ανοίξετε πρώτα τη σωστή λίστα.\n\n"
                ."1. Πατήστε τον μεγεθυντικό φακό δίπλα στο όνομα VetPal, ή γράψτε / οπουδήποτε στην εφαρμογή (και το Ctrl+K λειτουργεί).\n"
                ."2. Γράψτε δύο γράμματα ή περισσότερα: όνομα ζώου, όνομα ιδιοκτήτη, τηλέφωνο, ή κωδικό εγγραφής (P001).\n"
                ."3. Κάθε απάντηση λέει τι είδους εγγραφή είναι, και ένα ζώο λέει και σε ποιον ανήκει. Μετακινηθείτε με τα ↑ ↓ και πατήστε Enter, ή κάντε κλικ.\n"
                ."4. Το Esc κλείνει το πλαίσιο. Η Ακύρωση στην καρτέλα που άνοιξε σας φέρνει πίσω, όπως και το βέλος ← δίπλα στην αναζήτηση — στη λίστα που διαβάζατε, όσο κάτω κι αν είχατε φτάσει.\n\n"
                ."Το επώνυμο ενός ιδιοκτήτη βρίσκει και τα ζώα του εκτός από τον ίδιο, επειδή η λίστα των ασθενών δείχνει σε ποιον ανήκει καθένας.\n\n"
                ."Δείχνει λίγες από κάθε είδος, γιατί είναι τρόπος πρόσβασης και όχι λίστα: για όλες τις εγγραφές ενός είδους, ταξινομημένες ή φιλτραρισμένες, ανοίξτε εκείνη τη λίστα από το μενού και χρησιμοποιήστε τη δική της αναζήτηση.\n\n"
                .'Όλο το πληκτρολόγιο — το μενού, τα βέλη, το Ctrl+Enter για αποθήκευση, το Delete, το Backspace για επιστροφή — είναι στα Περισσότερα ▸ Οδηγίες ▸ Δουλειά χωρίς το ποντίκι.',
            ],
        ],
        'en' => [
            [
                'Adding an owner and their animal',
                "Every patient belongs to an owner, so the owner goes in first.\n\n"
                ."1. Owners on the rail, then + New: the name is all that is required, and the phone, the email, the VAT number and the address are on the same card.\n"
                ."2. Save, then + Add under Patients on that owner's card — the owner is filled in for you.\n"
                ."3. Give the animal its name, species and breed (only that species' breeds are offered), the date of birth, the sex and the microchip.\n"
                ."4. Save. The card then holds everything about the animal, in parts you unfold by clicking their headline: Details, Health, Registry details, Files, Appointments, Clinical History, Reminders and Medications, each saying how much it holds.\n\n"
                ."A second animal of the same owner is + Add again, never a second owner: that is what keeps one phone number, one address and one history behind the whole family.\n\n"
                ."Coming from another program? Don't type the back catalogue — Import brings the clients and their animals in from it, or from Excel.\n\n"
                .'The same with screenshots: More ▸ How to ▸ Owners and patients.',
            ],
            [
                'Booking an appointment, and moving it',
                "The week is on the Calendar, and a booking takes one click in it.\n\n"
                ."1. Open Calendar. ‹ Today › or the date box changes the week, and the vet list shows one vet only. Week and Day are beside them — on a phone the day opens by itself.\n"
                ."2. Click the empty slot you want: a small box opens for that day and hour. Choose the patient (the owner and their phone appear under it), write the reason, pick the vet and the room, and press Book. The calendar stays where it is and the appointment appears in it.\n"
                ."3. It lasts half an hour unless you give it an end time. More details… opens the full card, with what you have typed already in it.\n"
                ."4. Drag a scheduled appointment to move it, and drag its bottom edge to make it longer or shorter. Hold it at the edge of the week and the calendar steps on a week at a time.\n"
                ."5. Click it to change its status: Completed, Cancelled, No-show.\n\n"
                ."An hour that has already gone is allowed — dropping a card on yesterday is how you put right what the day really was, and nothing is sent to an owner about an hour that has passed.\n\n"
                ."Only a scheduled appointment can be deleted: what you did with the hour is the clinic's record and stays.\n\n"
                .'The same with screenshots: More ▸ How to ▸ Appointments and the calendar.',
            ],
            [
                'Writing up a visit, and the materials it used',
                "A visit is the clinical record, and it is also what takes the materials out of the stock.\n\n"
                ."1. On the patient's card, under Clinical History, press + Add. From an appointment's page the visit is linked to that appointment too.\n"
                ."2. Fill in the date, the weight in kg if you weighed the animal, the complaint, the diagnosis, the treatment and the notes.\n"
                ."3. Under Materials used press + Add material: the material, its lot (only that material's lots are offered) and the quantity.\n"
                ."4. Save. The visit and its materials are saved together: if one row is refused — an expired lot, for instance — nothing is saved and you are told which row and why.\n\n"
                ."The lot number stays on the visit, which is what you want for a passport and for a recall. Take a material row away and save, and the quantity goes back into stock.\n\n"
                ."Weigh them every time: Weight chart, in the Clinical History heading, draws the weights over time and downloads as a picture, to print or to attach.\n\n"
                .'The same with screenshots: More ▸ How to ▸ Visits and the materials used.',
            ],
            [
                'Reminders, and telling the owner',
                "A reminder is how a vaccine comes back to you a year later.\n\n"
                ."1. Reminders ▸ + New (or + Add on the patient's card). Choose the patient, a title and the first date — and a vet, if the reminder is theirs.\n"
                ."2. For a yearly vaccine set how often it repeats (days, months, years) and, if you like, how many times or an end date.\n"
                ."3. Save. Each date appears on the dashboard 7 days before it, red on the day itself and amber within two.\n"
                ."4. On the dashboard every notification and every upcoming appointment has an SMS button and an email button: one press tells that owner about that one thing. Once told, the button becomes a ✓ with Resend beside it, so nothing goes twice by accident.\n"
                ."5. Tell the owners, at the top of the dashboard, writes to everybody at once — the appointments of the day shown and of the day after it, and the reminders of the next 7 days. The button says how many messages that is before you press it.\n\n"
                ."An email address counts only once the owner has confirmed it: entering one sends them a one-time link, and until they press it the email button is greyed out and says why. An owner with no mobile gets no SMS button at all.\n\n"
                .'The same with screenshots: More ▸ How to ▸ Reminders, and Telling the owners.',
            ],
            [
                'Finding anything from one box',
                "One box searches the whole clinic, so you never have to open the right list first.\n\n"
                ."1. Press the magnifier beside the VetPal name, or type / anywhere in the app (Ctrl+K works too).\n"
                ."2. Type two letters or more: an animal's name, an owner's name, a phone number, or a record's code (P001).\n"
                ."3. Each answer says what kind of record it is, and an animal says whose it is. Walk them with ↑ ↓ and press Enter, or click one.\n"
                ."4. Esc closes the box. Cancel on the card it opened brings you back, and so does the ← arrow beside the search — to the list you were reading, as far down as you had read.\n\n"
                ."An owner's surname finds their animals as well as the owner, because the patients list shows whose each one is.\n\n"
                ."It shows a few of each kind, being a way in rather than a list: for everything of one kind, sorted or filtered, open that list from the menu and use the search box on it.\n\n"
                .'The whole keyboard — the menu, the arrows, Ctrl+Enter to save, Delete, Backspace to go back — is at More ▸ How to ▸ Working without the mouse.',
            ],
        ],
        'es' => [
            [
                'Añadir un propietario y su animal',
                "Cada paciente pertenece a un propietario, así que el propietario entra primero.\n\n"
                ."1. Propietarios en el menú, luego + Nuevo: solo el nombre es obligatorio, y el teléfono, el correo, el NIF (ΑΦΜ) y la dirección están en la misma ficha.\n"
                ."2. Guardar, y después + Añadir en Pacientes dentro de la ficha del propietario — el propietario se rellena solo.\n"
                ."3. Dé al animal su nombre, la especie y la raza (solo se ofrecen las razas de esa especie), la fecha de nacimiento, el sexo y el microchip.\n"
                ."4. Guardar. La ficha reúne entonces todo lo relativo al animal, en partes que se despliegan pulsando su título: Datos, Salud, Datos del registro, Archivos, Citas, Historial clínico, Recordatorios y Medicación, cada una con lo que contiene.\n\n"
                ."Un segundo animal del mismo propietario es otra vez + Añadir, nunca un segundo propietario: así un teléfono, una dirección y un historial sostienen a toda la familia.\n\n"
                ."¿Viene de otro programa? No teclee el pasado — Importar trae los clientes y sus animales desde él, o desde Excel.\n\n"
                .'Lo mismo con capturas: Más ▸ Cómo se usa ▸ Propietarios y pacientes.',
            ],
            [
                'Reservar una cita, y moverla',
                "La semana está en el Calendario, y una reserva es un clic dentro de él.\n\n"
                ."1. Abra Calendario. ‹ Hoy › o la casilla de fecha cambian de semana, y la lista de veterinarios muestra solo a uno. Al lado están Semana y Día — en un móvil se abre el día por sí mismo.\n"
                ."2. Haga clic en el hueco que quiera: se abre una pequeña caja para ese día y esa hora. Elija el paciente (debajo aparecen el propietario y su teléfono), escriba el motivo, elija el veterinario y la sala y pulse Reservar. El calendario se queda donde está y la cita aparece en él.\n"
                ."3. Dura media hora salvo que le dé una hora de fin. Más datos… abre la ficha completa, con lo que ya haya escrito.\n"
                ."4. Arrastre una cita programada para moverla, y su borde inferior para alargarla o acortarla. Si la mantiene en el borde de la semana, el calendario avanza de semana en semana.\n"
                ."5. Un clic en ella cambia su estado: Completada, Cancelada, No se presentó.\n\n"
                ."También se permite una hora que ya pasó — soltar una cita en el día de ayer es como se corrige lo que realmente ocurrió, y de una hora pasada no se envía nada al propietario.\n\n"
                ."Solo se puede eliminar una cita programada: lo que se hizo con la hora queda como registro de la clínica.\n\n"
                .'Lo mismo con capturas: Más ▸ Cómo se usa ▸ Citas y calendario.',
            ],
            [
                'Registrar una visita, y los materiales que usó',
                "La visita es el registro clínico, y es también lo que saca los materiales del stock.\n\n"
                ."1. En la ficha del paciente, en Historial clínico, pulse + Añadir. Desde la página de una cita la visita queda enlazada también a ella.\n"
                ."2. Rellene la fecha, el peso en kg si pesó al animal, el motivo, el diagnóstico, el tratamiento y las notas.\n"
                ."3. En Materiales usados pulse + Añadir material: el material, su lote (solo se ofrecen los de ese material) y la cantidad.\n"
                ."4. Guardar. La visita y sus materiales se guardan juntos: si una fila se rechaza — un lote caducado, por ejemplo — no se guarda nada y se le dice qué fila y por qué.\n\n"
                ."El número de lote queda en la visita, que es lo que hace falta para un pasaporte y para una retirada. Si quita una fila de material y guarda, la cantidad vuelve al stock.\n\n"
                ."Pese en cada visita: el Gráfico de peso, en el título del Historial clínico, dibuja los pesos en el tiempo y se descarga como imagen, para imprimir o adjuntar.\n\n"
                .'Lo mismo con capturas: Más ▸ Cómo se usa ▸ Visitas y materiales usados.',
            ],
            [
                'Recordatorios, y avisar al propietario',
                "Un recordatorio es como una vacuna vuelve a usted un año después.\n\n"
                ."1. Recordatorios ▸ + Nuevo (o + Añadir en la ficha del paciente). Elija el paciente, un título y la primera fecha — y un veterinario, si el recordatorio es suyo.\n"
                ."2. Para una vacuna anual indique cada cuánto se repite (días, meses, años) y, si quiere, cuántas veces o una fecha final.\n"
                ."3. Guardar. Cada fecha aparece en el panel 7 días antes, en rojo el día mismo y en ámbar dentro de dos.\n"
                ."4. En el panel cada notificación y cada cita próxima llevan un botón de SMS y uno de correo: una pulsación avisa a ese propietario solo de eso. Una vez avisado, el botón pasa a ser un ✓ con Reenviar al lado, para que nada salga dos veces sin querer.\n"
                ."5. Avisar a los propietarios, arriba en el panel, escribe a todos a la vez — las citas del día que ve y del día siguiente, y los recordatorios de los próximos 7 días. El botón dice cuántos mensajes son antes de pulsarlo.\n\n"
                ."Una dirección de correo solo vale cuando el propietario la ha confirmado: al introducirla se le envía un enlace de un solo uso, y mientras no lo pulse el botón de correo queda apagado y dice por qué. A un propietario sin móvil no se le muestra ningún botón de SMS.\n\n"
                .'Lo mismo con capturas: Más ▸ Cómo se usa ▸ Recordatorios, y Avisar a los propietarios.',
            ],
            [
                'Encontrarlo todo desde una sola caja',
                "Una sola caja busca en toda la clínica, sin tener que abrir antes la lista correcta.\n\n"
                ."1. Pulse la lupa junto al nombre VetPal, o escriba / en cualquier parte de la aplicación (Ctrl+K también vale).\n"
                ."2. Escriba dos letras o más: el nombre de un animal, el de un propietario, un teléfono, o el código de un registro (P001).\n"
                ."3. Cada respuesta dice de qué tipo de registro se trata, y un animal dice de quién es. Recórralas con ↑ ↓ y pulse Enter, o haga clic en una.\n"
                ."4. Esc cierra la caja. Cancelar en la ficha que abrió le devuelve, igual que la flecha ← junto al buscador — a la lista que leía, hasta donde había llegado.\n\n"
                ."El apellido de un propietario encuentra también sus animales, porque la lista de pacientes muestra de quién es cada uno.\n\n"
                ."Muestra unos pocos de cada tipo, porque es una entrada y no una lista: para todos los registros de un tipo, ordenados o filtrados, abra esa lista desde el menú y use su propio buscador.\n\n"
                .'Todo el teclado — el menú, las flechas, Ctrl+Enter para guardar, Delete, Backspace para volver — está en Más ▸ Cómo se usa ▸ Trabajar sin el ratón.',
            ],
        ],
        'it' => [
            [
                'Aggiungere un proprietario e il suo animale',
                "Ogni paziente appartiene a un proprietario, quindi il proprietario entra per primo.\n\n"
                ."1. Proprietari nel menu, poi + Nuovo: obbligatorio è solo il nome, e telefono, email, Partita IVA (ΑΦΜ) e indirizzo stanno nella stessa scheda.\n"
                ."2. Salva, poi + Aggiungi in Pazienti nella scheda del proprietario — il proprietario viene compilato da sé.\n"
                ."3. Dia all'animale il nome, la specie e la razza (sono proposte solo le razze di quella specie), la data di nascita, il sesso e il microchip.\n"
                ."4. Salva. La scheda raccoglie allora tutto ciò che riguarda l'animale, in parti che si aprono premendo il loro titolo: Dati, Salute, Dati del registro, File, Appuntamenti, Cartella clinica, Promemoria e Terapie, ognuna con quanto contiene.\n\n"
                ."Un secondo animale dello stesso proprietario è di nuovo + Aggiungi, mai un secondo proprietario: così un telefono, un indirizzo e una storia reggono tutta la famiglia.\n\n"
                ."Viene da un altro programma? Non ribatta tutto il pregresso — Importa porta i clienti e i loro animali da quello, o da Excel.\n\n"
                .'Lo stesso con le immagini: Altro ▸ Guida ▸ Proprietari e pazienti.',
            ],
            [
                'Prenotare un appuntamento, e spostarlo',
                "La settimana è nel Calendario, e una prenotazione è un clic al suo interno.\n\n"
                ."1. Apra Calendario. ‹ Oggi › o il campo data cambiano settimana, e l'elenco dei veterinari ne mostra uno solo. Accanto ci sono Settimana e Giorno — su un telefono si apre il giorno da sé.\n"
                ."2. Faccia clic sullo spazio libero che vuole: si apre una piccola casella per quel giorno e quell'ora. Scelga il paziente (sotto compaiono il proprietario e il suo telefono), scriva il motivo, scelga il veterinario e la sala e prema Prenota. Il calendario resta dov'è e l'appuntamento compare al suo interno.\n"
                ."3. Dura mezz'ora se non gli dà un'ora di fine. Più dati… apre la scheda completa, con quanto ha già scritto.\n"
                ."4. Trascini un appuntamento in programma per spostarlo, e il suo bordo inferiore per allungarlo o accorciarlo. Se lo tiene sul bordo della settimana, il calendario avanza di una settimana per volta.\n"
                ."5. Un clic su di esso ne cambia lo stato: Completato, Annullato, Non presentato.\n\n"
                ."È ammessa anche un'ora già passata — lasciare un appuntamento su ieri è il modo di correggere com'è andata davvero, e per un'ora passata non viene inviato nulla al proprietario.\n\n"
                ."Si può eliminare solo un appuntamento in programma: ciò che è stato fatto dell'ora resta come registro della clinica.\n\n"
                .'Lo stesso con le immagini: Altro ▸ Guida ▸ Appuntamenti e calendario.',
            ],
            [
                'Registrare una visita, e i materiali usati',
                "La visita è il registro clinico, ed è anche ciò che toglie i materiali dal magazzino.\n\n"
                ."1. Nella scheda del paziente, in Cartella clinica, prema + Aggiungi. Dalla pagina di un appuntamento la visita viene collegata anche ad esso.\n"
                ."2. Compili la data, il peso in kg se ha pesato l'animale, il motivo, la diagnosi, il trattamento e le note.\n"
                ."3. In Materiali usati prema + Aggiungi materiale: il materiale, il lotto (sono proposti solo quelli di quel materiale) e la quantità.\n"
                ."4. Salva. Visita e materiali si salvano insieme: se una riga viene rifiutata — un lotto scaduto, per esempio — non si salva nulla e le viene detto quale riga e perché.\n\n"
                ."Il numero di lotto resta nella visita, che è ciò che serve per un passaporto e per un richiamo. Se toglie una riga di materiale e salva, la quantità torna in magazzino.\n\n"
                ."Pesi a ogni visita: il Grafico del peso, nel titolo della Cartella clinica, disegna i pesi nel tempo e si scarica come immagine, da stampare o da allegare.\n\n"
                .'Lo stesso con le immagini: Altro ▸ Guida ▸ Visite e materiali usati.',
            ],
            [
                'Promemoria, e avvisare il proprietario',
                "Un promemoria è il modo in cui un vaccino torna da lei un anno dopo.\n\n"
                ."1. Promemoria ▸ + Nuovo (o + Aggiungi nella scheda del paziente). Scelga il paziente, un titolo e la prima data — e un veterinario, se il promemoria è suo.\n"
                ."2. Per un vaccino annuale indichi ogni quanto si ripete (giorni, mesi, anni) e, se vuole, quante volte o una data finale.\n"
                ."3. Salva. Ogni data compare sul pannello 7 giorni prima, in rosso il giorno stesso e in ambra entro due.\n"
                ."4. Sul pannello ogni notifica e ogni appuntamento in arrivo hanno un pulsante SMS e uno email: una pressione avvisa quel proprietario solo di quello. Una volta avvisato, il pulsante diventa un ✓ con Rinvia accanto, così nulla parte due volte per sbaglio.\n"
                ."5. Avvisa i proprietari, in cima al pannello, scrive a tutti in una volta — gli appuntamenti del giorno mostrato e del giorno dopo, e i promemoria dei 7 giorni successivi. Il pulsante dice quanti messaggi sono prima di premerlo.\n\n"
                ."Un indirizzo email vale solo quando il proprietario l'ha confermato: inserendolo gli viene inviato un collegamento valido una sola volta, e finché non lo preme il pulsante email è spento e dice perché. A un proprietario senza cellulare non viene mostrato alcun pulsante SMS.\n\n"
                .'Lo stesso con le immagini: Altro ▸ Guida ▸ Promemoria, e Avvisare i proprietari.',
            ],
            [
                'Trovare tutto da una sola casella',
                "Una sola casella cerca in tutta la clinica, senza dover aprire prima l'elenco giusto.\n\n"
                ."1. Prema la lente accanto al nome VetPal, oppure scriva / in qualunque punto dell'applicazione (va bene anche Ctrl+K).\n"
                ."2. Scriva due lettere o più: il nome di un animale, quello di un proprietario, un telefono, o il codice di un record (P001).\n"
                ."3. Ogni risposta dice di che tipo di record si tratta, e un animale dice di chi è. Le percorra con ↑ ↓ e prema Invio, oppure faccia clic.\n"
                ."4. Esc chiude la casella. Annulla nella scheda che ha aperto la riporta indietro, come la freccia ← accanto alla ricerca — all'elenco che stava leggendo, fin dove era arrivata.\n\n"
                ."Il cognome di un proprietario trova anche i suoi animali, perché l'elenco dei pazienti mostra di chi è ciascuno.\n\n"
                ."Mostra pochi record di ogni tipo, essendo una via d'accesso e non un elenco: per tutti i record di un tipo, ordinati o filtrati, apra quell'elenco dal menu e usi la sua ricerca.\n\n"
                .'Tutta la tastiera — il menu, le frecce, Ctrl+Enter per salvare, Delete, Backspace per tornare — è in Altro ▸ Guida ▸ Lavorare senza il mouse.',
            ],
        ],
    ];

    public function run(ForumService $forum, ForumRepository $posts): void
    {
        $admin = $this->administrator();
        [$written, $already] = $this->writeStaffPosts($forum, $posts, $admin, self::BOARD, self::GUIDES);

        $this->command->info(sprintf('Wrote %d how-to post(s) in %d language(s); %d were there already. Written by %s.',
            $written, count(self::GUIDES), $already, $admin->email));
    }
}
