import { Lang } from './i18n';

/** One question and its answer, with the guide's section that says more. */
export interface FaqItem {
  /** For the address's #fragment, so a question can be linked to (/faq#export). */
  id: string;
  q: string;
  a: string[];
  /** A section of the How to guide (core/how-to.ts) — linked only for a reader who is signed in. */
  guide?: string;
  /** The answer sends the reader to Help & feedback (/support): linked under it. */
  support?: boolean;
}

/** The questions in one language: the opening line, then the questions. */
export interface Faq {
  intro: string;
  items: FaqItem[];
}

/**
 * The frequently asked questions, per language — the terms' own pattern
 * (core/terms.ts) and for the same reason: this is prose and not interface,
 * so it is written out in each language rather than passed through i18n.t().
 *
 * The same questions in the same order in all four. The answers say what
 * the guide and the terms say, in fewer words; where the guide says more, the
 * question names its section in `guide`.
 */
export const FAQ: Record<Lang, Faq> = {
  en: {
    intro: 'Short answers to what practices ask us most.',
    items: [
      {
        id: 'what', guide: 'start', q: 'What is VetPal?',
        a: ['Practice-management software for veterinary clinics: clients and their animals, appointments, visits, medications and prescriptions, hospitalization, stock and the controlled-drugs register, the books, and a portal where owners read their own animals’ records.'],
      },
      {
        id: 'install', guide: 'tips', q: 'Do I need to install anything?',
        a: ['No. VetPal runs in the browser, on a computer, a tablet or a phone. Updates arrive by themselves: when a new version is ready a bar appears at the top until you press Reload.'],
      },
      {
        id: 'cost', guide: 'account', q: 'How much does it cost? Is there a free trial?',
        a: [
          'A new account can try VetPal free for a month, with everything in it. After that the practice chooses a plan; what each costs, how many colleagues it allows and how much file space it comes with are shown under Profile, without VAT.',
          'SMS are not part of a plan: they are bought in packages, and the ones you don’t send never expire.',
        ],
      },
      {
        id: 'colleagues', guide: 'account', q: 'Can my colleagues work in the same account?',
        a: ['Yes. The account holder invites them from Profile; each one signs in with their own email and password, and everybody reads and writes the same records. How many colleagues an account takes depends on its plan.'],
      },
      {
        id: 'privacy', q: 'Who can see my records?',
        a: [
          'Only the people in your practice. Your records are the practice’s own: they are never sold, never used for advertising and never shown to another practice, and they are stored on servers in the European Union.',
          'An owner sees only their own animals, in the portal, and only at practices that have their email address.',
        ],
      },
      {
        id: 'portal', guide: 'portal', q: 'Can my clients see their animals’ records?',
        a: ['Yes, in the owners’ portal, at no cost and with no SMS spent. The email address on an owner’s card is their way in: they ask for a link at portal.vetpal.net and choose a password. They read their animals, appointments, reminders, visits and the files you share; a visit’s notes are never shown, and nothing they do changes your records.'],
      },
      {
        id: 'shop', guide: 'shop', q: 'Can my clients order food and supplies from me?',
        a: ['Yes, through the portal, to collect and pay for at the clinic. Mark a material as sold in the portal and give it a selling price; owners order it, you set it aside and hand it over, and the stock and the books follow by themselves. Medicines are never offered: they are supplied on a prescription.'],
      },
      {
        id: 'import', guide: 'import', q: 'Can I bring my records from another program?',
        a: ['Yes. Export the clients, pets and, if you like, appointments, visits and medications from your previous program as CSV or Excel, and drop the files on Import. VetPal suggests which column fills which field, and you can check it before importing. Empty templates are there too, for lists kept by hand.'],
      },
      {
        id: 'export', guide: 'import', q: 'Can I take my data out?',
        a: ['Whenever you like. Export everything (.zip), at the bottom of Import, gives one Excel file per list; every list also exports on its own, and the clinical history, prescriptions and statements print. When a subscription ends, records are kept for 60 days and can still be downloaded.'],
      },
      {
        id: 'pet-gov', guide: 'pet-gov', q: 'Does VetPal send records to pet.gov.gr?',
        a: ['No — the registry allows no connection with other programs. VetPal keeps everything the registry asks for about an animal and its owner, laid out ready to copy and paste.'],
      },
      {
        id: 'password', q: 'I have forgotten my password.',
        a: [
          'On the sign-in page press «Forgot your password?», give the email address you sign in with and press «Send me a link». We email you a link to choose a new password; it works once, for an hour.',
          'Choose the new password and sign in with it. Every device that was signed in to your account is signed out. Once you are in, you can also change your password at any time under Profile.',
          'No email after a few minutes? Look in the spam folder and check the address, then ask for a new link — only the newest one works. If you no longer have that mailbox, write to us through the contact form.',
          'An owner of the portal asks for a new link on the portal’s own sign-in page.',
        ],
      },
      {
        id: 'languages', q: 'Which languages does VetPal speak?',
        a: ['Greek, English, Spanish and Italian. The flag at the top changes the language of the page; under Profile you choose the one VetPal opens in. Owners choose their own language in the portal, whatever your practice works in.'],
      },
      {
        id: 'forum', guide: 'forum', q: 'What is the forum?',
        a: [
          'A place where the practices on VetPal talk to each other: how something is done, what works for them, and what VetPal should do next. The link «Forum» is under More in the menu, and at the foot of every page; you write with the account you are signed in with. There is one forum per language: you read the one your page is in.',
          'Everything posted is signed with your name and your practice’s, and every practice on VetPal can read it — so write nothing that could say whose an owner or an animal is. Under Ideas and requests you vote for what VetPal should do next; the ideas with the most votes are the ones we read first.',
        ],
      },
      {
        id: 'help', guide: 'forum', support: true, q: 'Where do I ask for help?',
        a: ['Inside VetPal, under Help & feedback — the answer appears on the same page. Without an account, use the contact form. And the forum is where practices on VetPal share questions, tips and ideas with each other.'],
      },
    ],
  },

  el: {
    intro: 'Σύντομες απαντήσεις σε ό,τι μας ρωτούν πιο συχνά τα ιατρεία.',
    items: [
      {
        id: 'what', guide: 'start', q: 'Τι είναι το VetPal;',
        a: ['Πρόγραμμα διαχείρισης κτηνιατρείου: πελάτες και ζώα, ραντεβού, επισκέψεις, φαρμακευτική αγωγή και συνταγές, νοσηλεία, αποθήκη και βιβλίο ναρκωτικών, έσοδα και έξοδα, και μια πύλη όπου οι ιδιοκτήτες διαβάζουν το ιστορικό των ζώων τους.'],
      },
      {
        id: 'install', guide: 'tips', q: 'Χρειάζεται να εγκαταστήσω κάτι;',
        a: ['Όχι. Το VetPal δουλεύει στον browser, σε υπολογιστή, tablet ή κινητό. Οι ενημερώσεις έρχονται μόνες τους: όταν είναι έτοιμη νέα έκδοση, εμφανίζεται μια μπάρα στην κορυφή μέχρι να πατήσετε Ανανέωση.'],
      },
      {
        id: 'cost', guide: 'account', q: 'Πόσο κοστίζει; Υπάρχει δωρεάν δοκιμή;',
        a: [
          'Ένας νέος λογαριασμός δοκιμάζει το VetPal δωρεάν για έναν μήνα, με όλα μέσα. Μετά το ιατρείο διαλέγει πακέτο· τι κοστίζει το καθένα, πόσους συνεργάτες επιτρέπει και πόσο χώρο για αρχεία δίνει φαίνονται στο Προφίλ, χωρίς ΦΠΑ.',
          'Τα SMS δεν είναι μέρος του πακέτου: αγοράζονται σε πακέτα και όσα δεν στείλετε δεν λήγουν ποτέ.',
        ],
      },
      {
        id: 'colleagues', guide: 'account', q: 'Μπορούν οι συνεργάτες μου να δουλεύουν στον ίδιο λογαριασμό;',
        a: ['Ναι. Ο κάτοχος του λογαριασμού τους προσκαλεί από το Προφίλ· ο καθένας μπαίνει με το δικό του email και κωδικό, και όλοι διαβάζουν και γράφουν τις ίδιες εγγραφές. Πόσους συνεργάτες παίρνει ένας λογαριασμός εξαρτάται από το πακέτο του.'],
      },
      {
        id: 'privacy', q: 'Ποιος βλέπει τις εγγραφές μου;',
        a: [
          'Μόνο οι άνθρωποι του ιατρείου σας. Οι εγγραφές ανήκουν στο ιατρείο: δεν πωλούνται ποτέ, δεν χρησιμοποιούνται για διαφήμιση και δεν φαίνονται ποτέ σε άλλο ιατρείο, και φυλάσσονται σε servers στην Ευρωπαϊκή Ένωση.',
          'Ένας ιδιοκτήτης βλέπει μόνο τα δικά του ζώα, στην πύλη, και μόνο στα ιατρεία που έχουν το email του.',
        ],
      },
      {
        id: 'portal', guide: 'portal', q: 'Μπορούν οι πελάτες μου να δουν το ιστορικό των ζώων τους;',
        a: ['Ναι, στην πύλη ιδιοκτητών, χωρίς κόστος και χωρίς να ξοδεύονται SMS. Το email στην καρτέλα του ιδιοκτήτη είναι η είσοδός του: ζητά σύνδεσμο στο portal.vetpal.net και ορίζει κωδικό. Βλέπει τα ζώα του, τα ραντεβού, τις υπενθυμίσεις, τις επισκέψεις και τα αρχεία που μοιράζεστε μαζί του· οι σημειώσεις μιας επίσκεψης δεν φαίνονται ποτέ, και τίποτα απ’ όσα κάνει δεν αλλάζει τις εγγραφές σας.'],
      },
      {
        id: 'shop', guide: 'shop', q: 'Μπορούν οι πελάτες μου να παραγγέλνουν τροφές και είδη από εμένα;',
        a: ['Ναι, μέσα από τη σελίδα τους, για να τα παραλάβουν και να τα πληρώσουν στο ιατρείο. Ορίστε ένα υλικό ως διαθέσιμο στην πύλη και δώστε του τιμή πώλησης· οι ιδιοκτήτες το παραγγέλνουν, εσείς το ετοιμάζετε και το παραδίδετε, και το απόθεμα και τα έσοδα ενημερώνονται μόνα τους. Φάρμακα δεν προσφέρονται ποτέ: χορηγούνται με συνταγή.'],
      },
      {
        id: 'import', guide: 'import', q: 'Μπορώ να φέρω τις εγγραφές μου από άλλο πρόγραμμα;',
        a: ['Ναι. Εξαγάγετε από το προηγούμενο πρόγραμμα τους πελάτες, τα ζώα και, αν θέλετε, ραντεβού, επισκέψεις και φαρμακευτική αγωγή σε CSV ή Excel, και ρίξτε τα αρχεία στην Εισαγωγή. Το VetPal προτείνει ποια στήλη πάει σε ποιο πεδίο, και το ελέγχετε πριν την εισαγωγή. Υπάρχουν και κενά πρότυπα, για λίστες που κρατούσατε στο χέρι.'],
      },
      {
        id: 'export', guide: 'import', q: 'Μπορώ να πάρω τα δεδομένα μου;',
        a: ['Όποτε θέλετε. Η Εξαγωγή όλων (.zip), στο κάτω μέρος της Εισαγωγής, δίνει ένα αρχείο Excel ανά λίστα· κάθε λίστα εξάγεται και μόνη της, και το ιατρικό ιστορικό, οι συνταγές και οι δηλώσεις εκτυπώνονται. Όταν λήξει μια συνδρομή, οι εγγραφές κρατούνται 60 ημέρες και μπορούν ακόμη να κατέβουν.'],
      },
      {
        id: 'pet-gov', guide: 'pet-gov', q: 'Στέλνει το VetPal εγγραφές στο pet.gov.gr;',
        a: ['Όχι — το μητρώο δεν επιτρέπει σύνδεση με άλλα προγράμματα. Το VetPal κρατά ό,τι ζητά το μητρώο για ένα ζώο και τον ιδιοκτήτη του, έτοιμο για αντιγραφή και επικόλληση.'],
      },
      {
        id: 'password', q: 'Ξέχασα τον κωδικό μου.',
        a: [
          'Στη σελίδα σύνδεσης πατήστε «Ξεχάσατε τον κωδικό σας;», δώστε το email με το οποίο συνδέεστε και πατήστε «Στείλτε μου σύνδεσμο». Σας στέλνουμε με email έναν σύνδεσμο για να επιλέξετε νέο κωδικό· λειτουργεί μία φορά, για μία ώρα.',
          'Επιλέξτε τον νέο κωδικό και συνδεθείτε με αυτόν. Κάθε συσκευή που ήταν συνδεδεμένη στον λογαριασμό σας αποσυνδέεται. Μόλις μπείτε, μπορείτε επίσης να αλλάξετε τον κωδικό σας οποτεδήποτε στο Προφίλ.',
          'Δεν ήρθε email σε λίγα λεπτά; Κοιτάξτε στα ανεπιθύμητα και ελέγξτε τη διεύθυνση, και ζητήστε νέο σύνδεσμο — λειτουργεί μόνο ο πιο πρόσφατος. Αν δεν έχετε πια πρόσβαση σε εκείνο το email, γράψτε μας από τη φόρμα επικοινωνίας.',
          'Ένας ιδιοκτήτης στην πύλη ζητά νέο σύνδεσμο από τη σελίδα σύνδεσης της πύλης.',
        ],
      },
      {
        id: 'languages', q: 'Σε ποιες γλώσσες είναι το VetPal;',
        a: ['Ελληνικά, Αγγλικά, Ισπανικά και Ιταλικά. Η σημαία στην κορυφή αλλάζει τη γλώσσα της σελίδας· στο Προφίλ διαλέγετε σε ποια ανοίγει το VetPal. Οι ιδιοκτήτες διαλέγουν τη δική τους γλώσσα στην πύλη, όποια κι αν μιλά το ιατρείο σας.'],
      },
      {
        id: 'forum', guide: 'forum', q: 'Τι είναι το φόρουμ;',
        a: [
          'Ο τόπος όπου τα ιατρεία του VetPal μιλούν μεταξύ τους: πώς γίνεται κάτι, τι δουλεύει στο καθένα και τι θα θέλατε να κάνει το VetPal στη συνέχεια. Ο σύνδεσμος «Φόρουμ» είναι στο «Περισσότερα» του μενού και στο κάτω μέρος κάθε σελίδας· γράφετε με τον λογαριασμό με τον οποίο έχετε συνδεθεί. Υπάρχει ένα φόρουμ ανά γλώσσα: διαβάζετε εκείνο στη γλώσσα της σελίδας σας.',
          'Ό,τι γράφετε υπογράφεται με το όνομά σας και του ιατρείου σας και το διαβάζουν όλα τα ιατρεία του VetPal — γι’ αυτό μη γράφετε τίποτα που θα έδειχνε ποιος είναι ένας ιδιοκτήτης ή ένα ζώο. Στις Ιδέες και αιτήματα ψηφίζετε τι θα θέλατε να κάνει το VetPal στη συνέχεια· οι ιδέες με τις περισσότερες ψήφους είναι αυτές που διαβάζουμε πρώτες.',
        ],
      },
      {
        id: 'help', guide: 'forum', support: true, q: 'Πού ζητώ βοήθεια;',
        a: ['Μέσα στο VetPal, στη Βοήθεια & σχόλια — η απάντηση εμφανίζεται στην ίδια σελίδα. Χωρίς λογαριασμό, από τη φόρμα επικοινωνίας. Και στο φόρουμ τα ιατρεία του VetPal μοιράζονται ερωτήσεις, συμβουλές και ιδέες μεταξύ τους.'],
      },
    ],
  },

  es: {
    intro: 'Respuestas breves a lo que más nos preguntan las clínicas.',
    items: [
      {
        id: 'what', guide: 'start', q: '¿Qué es VetPal?',
        a: ['Un programa de gestión para clínicas veterinarias: clientes y sus animales, citas, visitas, medicación y recetas, hospitalización, existencias y el registro de estupefacientes, las cuentas, y un portal donde los propietarios leen el historial de sus animales.'],
      },
      {
        id: 'install', guide: 'tips', q: '¿Tengo que instalar algo?',
        a: ['No. VetPal funciona en el navegador, en un ordenador, una tableta o un móvil. Las actualizaciones llegan solas: cuando hay una versión nueva aparece una barra arriba hasta que pulsa Recargar.'],
      },
      {
        id: 'cost', guide: 'account', q: '¿Cuánto cuesta? ¿Hay una prueba gratuita?',
        a: [
          'Una cuenta nueva puede probar VetPal gratis durante un mes, con todo incluido. Después la clínica elige un plan; lo que cuesta cada uno, cuántos colegas permite y cuánto espacio para archivos incluye se muestran en Perfil, sin IVA.',
          'Los SMS no forman parte del plan: se compran por paquetes y los que no envíe no caducan nunca.',
        ],
      },
      {
        id: 'colleagues', guide: 'account', q: '¿Pueden mis colegas trabajar en la misma cuenta?',
        a: ['Sí. El titular de la cuenta los invita desde Perfil; cada uno entra con su propio correo y contraseña, y todos leen y escriben los mismos registros. Cuántos colegas admite una cuenta depende de su plan.'],
      },
      {
        id: 'privacy', q: '¿Quién puede ver mis registros?',
        a: [
          'Solo las personas de su clínica. Sus registros son de la clínica: nunca se venden, nunca se usan para publicidad y nunca se muestran a otra clínica, y se guardan en servidores de la Unión Europea.',
          'Un propietario solo ve sus propios animales, en el portal, y solo en las clínicas que tienen su correo.',
        ],
      },
      {
        id: 'portal', guide: 'portal', q: '¿Pueden mis clientes ver el historial de sus animales?',
        a: ['Sí, en el portal de propietarios, sin coste y sin gastar SMS. El correo de la ficha del propietario es su forma de entrar: pide un enlace en portal.vetpal.net y elige una contraseña. Ve sus animales, citas, recordatorios, visitas y los archivos que usted comparta; las notas de una visita nunca se muestran, y nada de lo que haga cambia sus registros.'],
      },
      {
        id: 'shop', guide: 'shop', q: '¿Pueden mis clientes pedirme comida y artículos?',
        a: ['Sí, a través del portal, para recogerlos y pagarlos en la clínica. Marque un material como vendido en el portal y dele un precio de venta; los propietarios lo piden, usted lo prepara y lo entrega, y el stock y la contabilidad se actualizan solos. Nunca se ofrecen medicamentos: se dispensan con receta.'],
      },
      {
        id: 'import', guide: 'import', q: '¿Puedo traer mis registros desde otro programa?',
        a: ['Sí. Exporte desde su programa anterior los clientes, los animales y, si quiere, citas, visitas y medicación en CSV o Excel, y suelte los archivos en Importar. VetPal propone qué columna va a cada campo, y puede comprobarlo antes de importar. También hay plantillas vacías, para listas llevadas a mano.'],
      },
      {
        id: 'export', guide: 'import', q: '¿Puedo sacar mis datos?',
        a: ['Cuando quiera. Exportar todo (.zip), al pie de Importar, da un archivo Excel por lista; cada lista también se exporta por separado, y el historial clínico, las recetas y las declaraciones se imprimen. Cuando termina una suscripción, los registros se guardan 60 días y todavía se pueden descargar.'],
      },
      {
        id: 'pet-gov', guide: 'pet-gov', q: '¿Envía VetPal los registros a pet.gov.gr?',
        a: ['No — el registro no permite conexión con otros programas. VetPal guarda todo lo que el registro pide sobre un animal y su propietario, listo para copiar y pegar.'],
      },
      {
        id: 'password', q: 'He olvidado mi contraseña.',
        a: [
          'En la página de inicio de sesión pulse «¿Ha olvidado su contraseña?», indique el correo con el que inicia sesión y pulse «Envíeme un enlace». Le enviamos por correo un enlace para elegir una contraseña nueva; funciona una sola vez, durante una hora.',
          'Elija la contraseña nueva e inicie sesión con ella. Todos los dispositivos que tenían la sesión abierta en su cuenta quedan desconectados. Una vez dentro, también puede cambiar la contraseña cuando quiera en Perfil.',
          '¿No llega el correo en unos minutos? Mire en la carpeta de spam y compruebe la dirección, y pida un enlace nuevo — solo funciona el más reciente. Si ya no tiene acceso a ese buzón, escríbanos desde el formulario de contacto.',
          'Un propietario del portal pide un enlace nuevo en la página de inicio de sesión del propio portal.',
        ],
      },
      {
        id: 'languages', q: '¿En qué idiomas está VetPal?',
        a: ['Griego, inglés, español e italiano. La bandera de arriba cambia el idioma de la página; en Perfil elige en cuál se abre VetPal. Los propietarios eligen su propio idioma en el portal, sea cual sea el de su clínica.'],
      },
      {
        id: 'forum', guide: 'forum', q: '¿Qué es el foro?',
        a: [
          'Un lugar donde las clínicas de VetPal hablan entre sí: cómo se hace algo, qué les funciona y qué debería hacer VetPal a continuación. El enlace «Foro» está en Más, en el menú, y al pie de cada página; escribe con la cuenta con la que ha iniciado sesión. Hay un foro por idioma: lee el del idioma de su página.',
          'Todo lo publicado lleva su nombre y el de su clínica, y cualquier clínica de VetPal puede leerlo — así que no escriba nada que diga de quién es un propietario o un animal. En Ideas y peticiones vota lo que VetPal debería hacer a continuación; las ideas con más votos son las que leemos primero.',
        ],
      },
      {
        id: 'help', guide: 'forum', support: true, q: '¿Dónde pido ayuda?',
        a: ['Dentro de VetPal, en Ayuda y comentarios — la respuesta aparece en la misma página. Sin cuenta, con el formulario de contacto. Y en el foro las clínicas de VetPal comparten preguntas, consejos e ideas entre sí.'],
      },
    ],
  },

  it: {
    intro: 'Risposte brevi a ciò che le cliniche ci chiedono più spesso.',
    items: [
      {
        id: 'what', guide: 'start', q: 'Che cos’è VetPal?',
        a: ['Un gestionale per cliniche veterinarie: clienti e i loro animali, appuntamenti, visite, terapie e ricette, ricoveri, magazzino e registro degli stupefacenti, la contabilità, e un portale in cui i proprietari leggono la storia dei propri animali.'],
      },
      {
        id: 'install', guide: 'tips', q: 'Devo installare qualcosa?',
        a: ['No. VetPal funziona nel browser, su computer, tablet o telefono. Gli aggiornamenti arrivano da soli: quando una nuova versione è pronta compare una barra in alto finché non si preme Ricarica.'],
      },
      {
        id: 'cost', guide: 'account', q: 'Quanto costa? C’è una prova gratuita?',
        a: [
          'Un nuovo account può provare VetPal gratis per un mese, con tutto incluso. Poi la clinica sceglie un piano; quanto costa ciascuno, quanti colleghi consente e quanto spazio per i file offre sono indicati nel Profilo, IVA esclusa.',
          'Gli SMS non fanno parte del piano: si acquistano a pacchetti e quelli non inviati non scadono mai.',
        ],
      },
      {
        id: 'colleagues', guide: 'account', q: 'I miei colleghi possono lavorare nello stesso account?',
        a: ['Sì. Il titolare dell’account li invita dal Profilo; ognuno accede con la propria email e password, e tutti leggono e scrivono gli stessi dati. Quanti colleghi accoglie un account dipende dal suo piano.'],
      },
      {
        id: 'privacy', q: 'Chi può vedere i miei dati?',
        a: [
          'Solo le persone della vostra clinica. I dati sono della clinica: non vengono mai venduti, mai usati per pubblicità e mai mostrati a un’altra clinica, e sono conservati su server nell’Unione Europea.',
          'Un proprietario vede solo i propri animali, nel portale, e solo nelle cliniche che hanno la sua email.',
        ],
      },
      {
        id: 'portal', guide: 'portal', q: 'I miei clienti possono vedere la storia dei loro animali?',
        a: ['Sì, nel portale dei proprietari, senza costi e senza spendere SMS. L’email sulla scheda del proprietario è il suo accesso: chiede un link su portal.vetpal.net e sceglie una password. Vede i suoi animali, gli appuntamenti, i promemoria, le visite e i file che condividete; le note di una visita non sono mai mostrate, e nulla di ciò che fa cambia i vostri dati.'],
      },
      {
        id: 'shop', guide: 'shop', q: 'I miei clienti possono ordinarmi cibo e articoli?',
        a: ['Sì, tramite il portale, da ritirare e pagare in clinica. Segni un materiale come venduto nel portale e gli dia un prezzo di vendita; i proprietari lo ordinano, lei lo prepara e lo consegna, e scorte e contabilità si aggiornano da sole. I farmaci non vengono mai offerti: si danno con ricetta.'],
      },
      {
        id: 'import', guide: 'import', q: 'Posso portare i miei dati da un altro programma?',
        a: ['Sì. Esportate dal programma precedente i clienti, gli animali e, se volete, appuntamenti, visite e terapie in CSV o Excel, e trascinate i file in Importa. VetPal propone quale colonna va in quale campo, e potete controllarlo prima di importare. Ci sono anche modelli vuoti, per elenchi tenuti a mano.'],
      },
      {
        id: 'export', guide: 'import', q: 'Posso portare via i miei dati?',
        a: ['Quando volete. Esporta tutto (.zip), in fondo a Importa, dà un file Excel per elenco; ogni elenco si esporta anche da solo, e la storia clinica, le ricette e le dichiarazioni si stampano. Quando un abbonamento termina, i dati sono conservati per 60 giorni e si possono ancora scaricare.'],
      },
      {
        id: 'pet-gov', guide: 'pet-gov', q: 'VetPal invia i dati a pet.gov.gr?',
        a: ['No — il registro non consente collegamenti con altri programmi. VetPal conserva tutto ciò che il registro chiede su un animale e il suo proprietario, pronto da copiare e incollare.'],
      },
      {
        id: 'password', q: 'Ho dimenticato la password.',
        a: [
          'Nella pagina di accesso prema «Ha dimenticato la password?», indichi l’email con cui accede e prema «Inviami un collegamento». Le inviamo per email un collegamento per scegliere una nuova password; funziona una sola volta, per un’ora.',
          'Scelga la nuova password e acceda con quella. Ogni dispositivo collegato al suo account viene disconnesso. Una volta dentro, può anche cambiare la password quando vuole nel Profilo.',
          'Nessuna email dopo qualche minuto? Guardi nella cartella spam e controlli l’indirizzo, poi chieda un nuovo collegamento — funziona solo il più recente. Se non ha più accesso a quella casella, ci scriva dal modulo di contatto.',
          'Un proprietario del portale chiede un nuovo link dalla pagina di accesso del portale stesso.',
        ],
      },
      {
        id: 'languages', q: 'In quali lingue è VetPal?',
        a: ['Greco, inglese, spagnolo e italiano. La bandiera in alto cambia la lingua della pagina; nel Profilo si sceglie quella in cui VetPal si apre. I proprietari scelgono la propria lingua nel portale, qualunque sia quella della vostra clinica.'],
      },
      {
        id: 'forum', guide: 'forum', q: 'Che cos’è il forum?',
        a: [
          'Un luogo dove le cliniche di VetPal parlano tra loro: come si fa una cosa, che cosa funziona da loro e che cosa dovrebbe fare VetPal in futuro. Il link «Forum» è in Altro, nel menu, e in fondo a ogni pagina; si scrive con l’account con cui si è entrati. C’è un forum per lingua: si legge quello della lingua della pagina.',
          'Tutto ciò che si pubblica porta il proprio nome e quello della clinica, e ogni clinica su VetPal può leggerlo — quindi non scrivete nulla che dica di chi è un proprietario o un animale. In Idee e richieste si vota ciò che VetPal dovrebbe fare in futuro; le idee con più voti sono quelle che leggiamo per prime.',
        ],
      },
      {
        id: 'help', guide: 'forum', support: true, q: 'Dove chiedo aiuto?',
        a: ['Dentro VetPal, in Aiuto e suggerimenti — la risposta compare nella stessa pagina. Senza account, con il modulo di contatto. E nel forum le cliniche di VetPal condividono domande, consigli e idee tra loro.'],
      },
    ],
  },
};
