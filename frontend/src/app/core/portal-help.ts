import { Lang } from './i18n';

/** One part of the portal's help: a heading and what it says. */
export interface PortalHelpSection {
  /** For the address's #fragment, so a part can be linked to (/portal/help#requests). */
  id: string;
  title: string;
  body: string[];
}

/** The help in one language: the opening line, then its parts. */
export interface PortalHelp {
  intro: string;
  sections: PortalHelpSection[];
}

/**
 * **How the owners' portal is used, for the owner** (portal/portal-help-page.ts,
 * «Help» in the portal's menu). Prose and not interface, so written out per
 * language as the FAQ (core/faq.ts) and the terms are, not passed through
 * i18n.t().
 *
 * The same parts in the same order in all four. It is written for the reader
 * the portal is for — a client of a practice, not the practice — and names
 * every button by the words the portal draws on it in that language, so a
 * change to one of those words is a change here too. What the clinic is told
 * about the portal is the guide's (core/how-to.ts, «The owners' portal»).
 */
export const PORTAL_HELP: Record<Lang, PortalHelp> = {
  en: {
    intro: 'The portal is where you read what your vet keeps about your animals — and ask them for an appointment. Here is how it works.',
    sections: [
      {
        id: 'sign-in', title: 'Signing in',
        body: [
          'Your way in is the email address your clinic has on your card. On the sign-in page, give that address and press «Send me a link»: we email you a link to choose a password with. It works once, for 7 days.',
          'Forgotten your password? Do the same again: the new link lets you choose a new one.',
          'No email arrives? Look in your spam folder, and check with your clinic that they have your address right — only they can change it.',
        ],
      },
      {
        id: 'animals', title: 'My animals',
        body: [
          'The first page shows every animal of yours, at every clinic that has your email address — each under the name of the clinic that looks after it.',
          'Under them: the next appointments, what your animals are due in the next seven days, the documents your vet has shared with you, and your requests for an appointment. Press an animal to open its own page.',
          'Everything here is kept by your clinic. If something is wrong — a name, a date of birth, a weight — ask them to change it.',
        ],
      },
      {
        id: 'pet', title: 'An animal’s page',
        body: [
          'At the top: its photo and its details — microchip, passport number, date of birth, weight. Below them, the rest is in parts that open with a press: appointments, reminders, visits, prescriptions and current medications, and the documents shared with you. Each heading says how much is behind it.',
          'A visit shows why your animal came, what the vet found and what was done. A prescription shows each medicine, how it is given, for how long, and until when it is valid.',
          '«Print the clinical history» gives you the whole record on paper, or as a PDF from the print window — useful for a new vet, a trip or a pet sitter.',
        ],
      },
      {
        id: 'requests', title: 'Asking for an appointment',
        body: [
          'Press «Request an appointment» on the first page or on an animal’s page. Choose the animal, say why, and pick a preferred day and the part of the day that suits you — morning, midday, evening or any time. You can add a second choice in case the first cannot be managed.',
          'It is a request, not a booking: the clinic chooses the exact time and confirms it. Until then it waits under «Your requests» as «Pending»; when they answer it becomes «Booked» — and the appointment appears with the others — or «Declined».',
          'While it is still pending you can take it back with «Withdraw». You can have up to five requests waiting at each clinic, for any day in the next six months.',
          'For anything urgent, telephone your clinic: a request is read when they are free to read it.',
        ],
      },
      {
        id: 'shop', title: 'Ordering food and supplies',
        body: [
          'Where your clinic sells things through the portal, the first page has a button «Order food and supplies». Choose how many of each with − and +, add a word for the clinic if you like, and press «Send the order».',
          'You collect your order at the clinic and pay for it there: nothing is paid online and nothing is delivered. The price you see, VAT included, is the price you pay.',
          'Your orders are listed below the shop. «Pending» means the clinic has not answered yet; «Ready to collect» means it is waiting for you; «Picked up» means it is done. A clinic that cannot fill one marks it «Declined».',
          'While an order is still pending you can take it back with «Withdraw». If something is not in stock, you can still order it: the clinic orders it in, and you collect it there.',
          'If you have asked to be told on your phone, you are told when an order is ready and when it is declined.',
        ],
      },
      {
        id: 'files', title: 'Documents and images',
        body: [
          'What your vet shares with you — a lab result, an X-ray, a report — is listed under «Shared with you». A picture opens over the page; an X-ray or scan opens in the viewer, where you can zoom and change the contrast; anything else opens in a new tab.',
          'The arrow beside a file saves it to your device; a study of many images is saved into a folder you choose.',
        ],
      },
      {
        id: 'notifications', title: 'Being told on your phone',
        body: [
          'Under «My details», press «Tell me on this device» and your clinic can let you know when an appointment is booked, moved or called off, when a reminder is set, when a document is shared with you and when a prescription is written. Nothing medical is ever in the message.',
          'It is per device: turn it on on each phone or computer you want to be told on.',
          'On an iPhone or iPad it only works once VetPal has been added to the home screen: in Safari, open the share menu, choose «Add to Home Screen», then open VetPal from there and turn it on.',
          'If the browser is blocking notifications, allow them in its own settings — the padlock beside the address — and try again.',
        ],
      },
      {
        id: 'install', title: 'VetPal as an app',
        body: [
          'Where your browser can, an «Install the app» button appears at the top: press it and VetPal opens from your home screen or desktop like any other app, without the browser around it. Where it cannot do it itself, the button tells you how.',
        ],
      },
      {
        id: 'details', title: 'My details',
        body: [
          '«My details» — or your name at the top — is where you change your name and your password. Changing the password signs you out everywhere else.',
          'Your email address is shown there but cannot be changed: it is what your clinic has for you. Ask them to change it, and sign in with the new one afterwards.',
          '«Close my portal account» closes your way in and nothing else: your animals’ records stay with your clinic, and you can set a password again whenever you like.',
        ],
      },
      {
        id: 'language', title: 'Language and appearance',
        body: [
          'The flag at the top right changes the language: Greek, English, Spanish or Italian, whatever language your clinic works in. Beside it you choose a light or a dark page.',
        ],
      },
      {
        id: 'privacy', title: 'What you see, and who sees it',
        body: [
          'You read; you cannot change anything. Nothing you do here changes your clinic’s records.',
          'Your vet’s private notes are never shown, and neither is an appointment that has been cancelled.',
          'If you are a client of more than one clinic, you see them all here, each record under its own clinic — and no clinic sees anything of another’s.',
          'Anything else — a question about a visit, a medicine or a bill — is for your clinic: they know your animal.',
        ],
      },
    ],
  },

  el: {
    intro: 'Στην πύλη διαβάζετε ό,τι κρατά ο κτηνίατρός σας για τα ζώα σας — και του ζητάτε ραντεβού. Δείτε πώς λειτουργεί.',
    sections: [
      {
        id: 'sign-in', title: 'Σύνδεση',
        body: [
          'Η είσοδός σας είναι το email που έχει το ιατρείο σας στην καρτέλα σας. Στη σελίδα σύνδεσης δώστε αυτή τη διεύθυνση και πατήστε «Στείλτε μου σύνδεσμο»: σας στέλνουμε με email έναν σύνδεσμο για να επιλέξετε κωδικό. Λειτουργεί μία φορά, για 7 ημέρες.',
          'Ξεχάσατε τον κωδικό σας; Κάντε ακριβώς το ίδιο: ο νέος σύνδεσμος σας αφήνει να επιλέξετε νέο κωδικό.',
          'Δεν ήρθε email; Κοιτάξτε στα ανεπιθύμητα και ελέγξτε με το ιατρείο σας ότι έχει σωστά τη διεύθυνσή σας — μόνο εκείνο μπορεί να την αλλάξει.',
        ],
      },
      {
        id: 'animals', title: 'Τα ζώα μου',
        body: [
          'Η πρώτη σελίδα δείχνει κάθε ζώο σας, σε κάθε ιατρείο που έχει το email σας — το καθένα κάτω από το όνομα του ιατρείου που το φροντίζει.',
          'Από κάτω: τα επόμενα ραντεβού, τι έχουν προγραμματισμένο τα ζώα σας τις επόμενες επτά ημέρες, τα έγγραφα που σας έχει κοινοποιήσει ο κτηνίατρος και τα αιτήματά σας για ραντεβού. Πατήστε ένα ζώο για να ανοίξετε τη δική του σελίδα.',
          'Όλα εδώ τα κρατά το ιατρείο σας. Αν κάτι είναι λάθος — ένα όνομα, μια ημερομηνία γέννησης, ένα βάρος — ζητήστε του να το διορθώσει.',
        ],
      },
      {
        id: 'pet', title: 'Η σελίδα ενός ζώου',
        body: [
          'Στην κορυφή: η φωτογραφία και τα στοιχεία του — microchip, αριθμός διαβατηρίου, ημερομηνία γέννησης, βάρος. Από κάτω, τα υπόλοιπα είναι σε ενότητες που ανοίγουν με ένα πάτημα: ραντεβού, υπενθυμίσεις, επισκέψεις, συνταγές και τρέχουσα φαρμακευτική αγωγή, και τα έγγραφα που σας έχουν κοινοποιηθεί. Κάθε επικεφαλίδα λέει πόσα υπάρχουν μέσα.',
          'Μια επίσκεψη δείχνει γιατί ήρθε το ζώο σας, τι βρήκε ο κτηνίατρος και τι έγινε. Μια συνταγή δείχνει κάθε φάρμακο, πώς δίνεται, για πόσο και μέχρι πότε ισχύει.',
          'Η «Εκτύπωση ιστορικού» σας δίνει όλο το ιστορικό σε χαρτί, ή σε PDF από το παράθυρο εκτύπωσης — χρήσιμο για νέο κτηνίατρο, για ένα ταξίδι ή για όποιον φροντίζει το ζώο σας.',
        ],
      },
      {
        id: 'requests', title: 'Αίτημα για ραντεβού',
        body: [
          'Πατήστε «Ζητήστε ραντεβού» στην πρώτη σελίδα ή στη σελίδα ενός ζώου. Διαλέξτε το ζώο, γράψτε τον λόγο και επιλέξτε μια ημέρα προτίμησης και την ώρα της ημέρας που σας βολεύει — πρωί, μεσημέρι, απόγευμα ή οποιαδήποτε ώρα. Μπορείτε να προσθέσετε και δεύτερη επιλογή, σε περίπτωση που η πρώτη δεν γίνεται.',
          'Είναι αίτημα, όχι κράτηση: το ιατρείο διαλέγει την ακριβή ώρα και την επιβεβαιώνει. Μέχρι τότε περιμένει στα «Τα αιτήματά σας» ως «Σε αναμονή»· όταν απαντήσει γίνεται «Κλείστηκε» — και το ραντεβού εμφανίζεται μαζί με τα υπόλοιπα — ή «Απορρίφθηκε».',
          'Όσο είναι ακόμη σε αναμονή μπορείτε να το πάρετε πίσω με την «Απόσυρση». Μπορείτε να έχετε έως πέντε αιτήματα σε αναμονή σε κάθε ιατρείο, για οποιαδήποτε ημέρα των επόμενων έξι μηνών.',
          'Για κάτι επείγον, τηλεφωνήστε στο ιατρείο σας: ένα αίτημα διαβάζεται όταν το ιατρείο βρει χρόνο να το διαβάσει.',
        ],
      },
      {
        id: 'shop', title: 'Παραγγελία τροφών και ειδών',
        body: [
          'Αν το ιατρείο σας πουλά είδη μέσω της πύλης, η πρώτη σελίδα έχει το κουμπί «Παραγγελία τροφών και ειδών». Διαλέξτε πόσα από το καθένα με τα − και +, γράψτε αν θέλετε ένα μήνυμα στο ιατρείο και πατήστε «Αποστολή παραγγελίας».',
          'Παραλαμβάνετε την παραγγελία στο ιατρείο και την πληρώνετε εκεί: τίποτα δεν πληρώνεται online και τίποτα δεν σας αποστέλλεται. Η τιμή που βλέπετε, με ΦΠΑ, είναι αυτή που πληρώνετε.',
          'Οι παραγγελίες σας εμφανίζονται κάτω από τα είδη. «Σε αναμονή» σημαίνει ότι το ιατρείο δεν έχει απαντήσει ακόμη· «Έτοιμη για παραλαβή» ότι σας περιμένει· «Παραλήφθηκε» ότι ολοκληρώθηκε. Αν το ιατρείο δεν μπορεί να την εκτελέσει, τη σημειώνει «Απορρίφθηκε».',
          'Όσο μια παραγγελία είναι σε αναμονή, μπορείτε να την πάρετε πίσω με την «Απόσυρση». Κάτι που δεν υπάρχει σε απόθεμα παραγγέλνεται κανονικά: το ιατρείο θα το παραγγείλει και θα το παραλάβετε από εκεί.',
          'Αν έχετε ζητήσει ειδοποιήσεις στο κινητό, ειδοποιείστε όταν μια παραγγελία είναι έτοιμη και όταν απορρίπτεται.',
        ],
      },
      {
        id: 'files', title: 'Έγγραφα και εικόνες',
        body: [
          'Ό,τι σας κοινοποιεί ο κτηνίατρος — μια εξέταση, μια ακτινογραφία, μια αναφορά — εμφανίζεται στα «Κοινοποιημένα σε εσάς». Μια φωτογραφία ανοίγει πάνω από τη σελίδα· μια ακτινογραφία ή τομογραφία ανοίγει στο πρόγραμμα προβολής, όπου μπορείτε να μεγεθύνετε και να αλλάξετε την αντίθεση· οτιδήποτε άλλο ανοίγει σε νέα καρτέλα.',
          'Το βέλος δίπλα σε ένα αρχείο το αποθηκεύει στη συσκευή σας· μια μελέτη με πολλές εικόνες αποθηκεύεται σε φάκελο που επιλέγετε.',
        ],
      },
      {
        id: 'notifications', title: 'Ειδοποιήσεις στο κινητό σας',
        body: [
          'Στα «Τα στοιχεία μου» πατήστε «Να ειδοποιούμαι σε αυτή τη συσκευή» και το ιατρείο σας μπορεί να σας ειδοποιεί όταν κλείνεται, μετακινείται ή ακυρώνεται ένα ραντεβού, όταν ορίζεται μια υπενθύμιση, όταν σας κοινοποιείται ένα έγγραφο και όταν γράφεται μια συνταγή. Κανένα ιατρικό στοιχείο δεν μπαίνει ποτέ στο μήνυμα.',
          'Ισχύει ανά συσκευή: ενεργοποιήστε το σε κάθε κινητό ή υπολογιστή όπου θέλετε να ειδοποιείστε.',
          'Σε iPhone ή iPad λειτουργεί μόνο αφού προσθέσετε το VetPal στην οθόνη αφετηρίας: στο Safari ανοίξτε το μενού κοινοποίησης, επιλέξτε «Προσθήκη στην οθόνη αφετηρίας», ανοίξτε το VetPal από εκεί και ενεργοποιήστε το.',
          'Αν ο φυλλομετρητής μπλοκάρει τις ειδοποιήσεις, επιτρέψτε τις στις δικές του ρυθμίσεις — το λουκέτο δίπλα στη διεύθυνση — και δοκιμάστε ξανά.',
        ],
      },
      {
        id: 'install', title: 'Το VetPal ως εφαρμογή',
        body: [
          'Όπου ο φυλλομετρητής σας το επιτρέπει, στην κορυφή εμφανίζεται το κουμπί «Εγκατάσταση εφαρμογής»: πατήστε το και το VetPal ανοίγει από την οθόνη αφετηρίας ή την επιφάνεια εργασίας σαν κάθε άλλη εφαρμογή, χωρίς τον φυλλομετρητή γύρω του. Όπου δεν μπορεί να το κάνει μόνος του, το κουμπί σας λέει πώς.',
        ],
      },
      {
        id: 'details', title: 'Τα στοιχεία μου',
        body: [
          'Στα «Τα στοιχεία μου» — ή πατώντας το όνομά σας στην κορυφή — αλλάζετε το όνομά σας και τον κωδικό σας. Η αλλαγή κωδικού σας αποσυνδέει από κάθε άλλη συσκευή.',
          'Το email σας φαίνεται εκεί αλλά δεν αλλάζει: είναι αυτό που έχει το ιατρείο σας. Ζητήστε του να το αλλάξει και συνδεθείτε μετά με το νέο.',
          'Το «Κλείσιμο του λογαριασμού μου» κλείνει την είσοδό σας και τίποτε άλλο: το ιστορικό των ζώων σας μένει στο ιατρείο, και μπορείτε να ορίσετε ξανά κωδικό όποτε θέλετε.',
        ],
      },
      {
        id: 'language', title: 'Γλώσσα και εμφάνιση',
        body: [
          'Η σημαία πάνω δεξιά αλλάζει τη γλώσσα: ελληνικά, αγγλικά, ισπανικά ή ιταλικά, όποια γλώσσα κι αν μιλά το ιατρείο σας. Δίπλα της διαλέγετε φωτεινή ή σκοτεινή σελίδα.',
        ],
      },
      {
        id: 'privacy', title: 'Τι βλέπετε και ποιος το βλέπει',
        body: [
          'Διαβάζετε· δεν αλλάζετε τίποτα. Τίποτα απ’ όσα κάνετε εδώ δεν αλλάζει τα αρχεία του ιατρείου σας.',
          'Οι προσωπικές σημειώσεις του κτηνιάτρου δεν φαίνονται ποτέ, ούτε ένα ραντεβού που έχει ακυρωθεί.',
          'Αν είστε πελάτης σε περισσότερα από ένα ιατρεία, τα βλέπετε όλα εδώ, την κάθε εγγραφή κάτω από το δικό της ιατρείο — και κανένα ιατρείο δεν βλέπει τίποτα από τα άλλα.',
          'Για οτιδήποτε άλλο — μια ερώτηση για μια επίσκεψη, ένα φάρμακο ή έναν λογαριασμό — απευθυνθείτε στο ιατρείο σας: εκείνο γνωρίζει το ζώο σας.',
        ],
      },
    ],
  },

  es: {
    intro: 'El portal es donde lee lo que su veterinario guarda de sus animales — y le pide una cita. Así funciona.',
    sections: [
      {
        id: 'sign-in', title: 'Iniciar sesión',
        body: [
          'Su forma de entrar es el correo que su clínica tiene en su ficha. En la página de inicio de sesión, indique esa dirección y pulse «Envíeme un enlace»: le enviamos por correo un enlace para elegir una contraseña. Funciona una sola vez, durante 7 días.',
          '¿Ha olvidado su contraseña? Haga lo mismo: el enlace nuevo le permite elegir otra.',
          '¿No llega el correo? Mire en la carpeta de spam y compruebe con su clínica que tiene bien su dirección — solo ella puede cambiarla.',
        ],
      },
      {
        id: 'animals', title: 'Mis animales',
        body: [
          'La primera página muestra todos sus animales, en cada clínica que tiene su correo — cada uno bajo el nombre de la clínica que lo atiende.',
          'Debajo: las próximas citas, lo que les toca a sus animales en los próximos siete días, los documentos que su veterinario ha compartido con usted y sus solicitudes de cita. Pulse un animal para abrir su propia página.',
          'Todo lo que ve aquí lo guarda su clínica. Si algo no es correcto — un nombre, una fecha de nacimiento, un peso — pídales que lo cambien.',
        ],
      },
      {
        id: 'pet', title: 'La página de un animal',
        body: [
          'Arriba: su foto y sus datos — microchip, número de pasaporte, fecha de nacimiento, peso. Debajo, el resto está en apartados que se abren con un toque: citas, recordatorios, visitas, recetas y medicación actual, y los documentos compartidos con usted. Cada título dice cuánto hay dentro.',
          'Una visita muestra por qué vino su animal, qué encontró el veterinario y qué se hizo. Una receta muestra cada medicamento, cómo se administra, durante cuánto tiempo y hasta cuándo es válida.',
          '«Imprimir el historial» le da el historial completo en papel, o en PDF desde la ventana de impresión — útil para un veterinario nuevo, un viaje o quien cuide de su animal.',
        ],
      },
      {
        id: 'requests', title: 'Pedir una cita',
        body: [
          'Pulse «Solicitar una cita» en la primera página o en la de un animal. Elija el animal, diga el motivo y escoja un día preferido y la franja del día que le venga bien — mañana, mediodía, tarde o cualquier hora. Puede añadir una segunda opción por si la primera no es posible.',
          'Es una solicitud, no una reserva: la clínica elige la hora exacta y la confirma. Hasta entonces espera en «Sus solicitudes» como «Pendiente»; cuando respondan pasa a «Reservada» — y la cita aparece con las demás — o a «Rechazada».',
          'Mientras siga pendiente puede retirarla con «Retirar». Puede tener hasta cinco solicitudes pendientes en cada clínica, para cualquier día de los próximos seis meses.',
          'Para algo urgente, llame a su clínica: una solicitud se lee cuando tienen tiempo de leerla.',
        ],
      },
      {
        id: 'shop', title: 'Pedir comida y artículos',
        body: [
          'Si su clínica vende artículos a través del portal, la primera página tiene el botón «Pedir comida y artículos». Elija cuántos de cada uno con − y +, deje una nota para la clínica si quiere y pulse «Enviar el pedido».',
          'Recoge el pedido en la clínica y lo paga allí: no se paga nada en línea ni se le envía nada. El precio que ve, IVA incluido, es el que paga.',
          'Sus pedidos aparecen debajo de los artículos. «Pendiente» significa que la clínica aún no ha respondido; «Listo para recoger», que le está esperando; «Recogido», que está hecho. Si la clínica no puede atenderlo, lo marca «Rechazada».',
          'Mientras un pedido siga pendiente puede retirarlo con «Retirar». Algo sin existencias se puede pedir igualmente: la clínica lo encarga y usted lo recoge allí.',
          'Si ha pedido avisos en su teléfono, se le avisa cuando un pedido está listo y cuando se rechaza.',
        ],
      },
      {
        id: 'files', title: 'Documentos e imágenes',
        body: [
          'Lo que su veterinario comparte con usted — un análisis, una radiografía, un informe — aparece en «Compartido con usted». Una foto se abre sobre la página; una radiografía o un escáner se abre en el visor, donde puede ampliar y cambiar el contraste; cualquier otra cosa se abre en una pestaña nueva.',
          'La flecha junto a un archivo lo guarda en su dispositivo; un estudio de muchas imágenes se guarda en la carpeta que usted elija.',
        ],
      },
      {
        id: 'notifications', title: 'Avisos en su teléfono',
        body: [
          'En «Mis datos», pulse «Avisarme en este dispositivo» y su clínica podrá avisarle cuando se reserve, cambie o anule una cita, cuando se programe un recordatorio, cuando se comparta un documento con usted y cuando se emita una receta. El mensaje nunca lleva nada médico.',
          'Va por dispositivo: actívelo en cada teléfono u ordenador en el que quiera recibir avisos.',
          'En un iPhone o iPad solo funciona si VetPal está en la pantalla de inicio: en Safari, abra el menú de compartir, elija «Añadir a pantalla de inicio», abra VetPal desde allí y actívelo.',
          'Si el navegador bloquea las notificaciones, permítalas en sus propios ajustes — el candado junto a la dirección — y vuelva a intentarlo.',
        ],
      },
      {
        id: 'install', title: 'VetPal como aplicación',
        body: [
          'Donde su navegador lo permite, aparece arriba el botón «Instalar la aplicación»: púlselo y VetPal se abre desde la pantalla de inicio o el escritorio como cualquier otra aplicación, sin el navegador alrededor. Donde no puede hacerlo por sí mismo, el botón le explica cómo.',
        ],
      },
      {
        id: 'details', title: 'Mis datos',
        body: [
          'En «Mis datos» — o pulsando su nombre arriba — cambia su nombre y su contraseña. Cambiar la contraseña cierra la sesión en todos los demás dispositivos.',
          'Su correo aparece ahí pero no se puede cambiar: es el que tiene su clínica. Pídales que lo cambien e inicie sesión después con el nuevo.',
          '«Cerrar mi cuenta» cierra su acceso y nada más: el historial de sus animales sigue en su clínica, y puede volver a elegir una contraseña cuando quiera.',
        ],
      },
      {
        id: 'language', title: 'Idioma y aspecto',
        body: [
          'La bandera de arriba a la derecha cambia el idioma: griego, inglés, español o italiano, sea cual sea el idioma de su clínica. A su lado elige una página clara u oscura.',
        ],
      },
      {
        id: 'privacy', title: 'Lo que ve y quién lo ve',
        body: [
          'Usted lee; no puede cambiar nada. Nada de lo que haga aquí cambia los registros de su clínica.',
          'Las notas privadas de su veterinario nunca se muestran, ni tampoco una cita anulada.',
          'Si es cliente de más de una clínica, aquí las ve todas, cada registro bajo su propia clínica — y ninguna clínica ve nada de las otras.',
          'Para cualquier otra cosa — una pregunta sobre una visita, un medicamento o una factura — diríjase a su clínica: ellos conocen a su animal.',
        ],
      },
    ],
  },

  it: {
    intro: 'Il portale è dove legge ciò che il suo veterinario conserva sui suoi animali — e gli chiede un appuntamento. Ecco come funziona.',
    sections: [
      {
        id: 'sign-in', title: 'Accedere',
        body: [
          'Il suo accesso è l’email che la sua clinica ha sulla sua scheda. Nella pagina di accesso indichi quell’indirizzo e prema «Inviami un collegamento»: le inviamo per email un collegamento per scegliere una password. Funziona una sola volta, per 7 giorni.',
          'Ha dimenticato la password? Faccia lo stesso: il nuovo collegamento le permette di sceglierne un’altra.',
          'Non arriva nessuna email? Guardi nella cartella spam e verifichi con la sua clinica che abbia il suo indirizzo giusto — solo la clinica può cambiarlo.',
        ],
      },
      {
        id: 'animals', title: 'I miei animali',
        body: [
          'La prima pagina mostra tutti i suoi animali, in ogni clinica che ha la sua email — ciascuno sotto il nome della clinica che lo segue.',
          'Sotto: i prossimi appuntamenti, cosa spetta ai suoi animali nei prossimi sette giorni, i documenti che il veterinario ha condiviso con lei e le sue richieste di appuntamento. Prema un animale per aprire la sua pagina.',
          'Tutto ciò che vede qui è conservato dalla sua clinica. Se qualcosa non è giusto — un nome, una data di nascita, un peso — chieda loro di correggerlo.',
        ],
      },
      {
        id: 'pet', title: 'La pagina di un animale',
        body: [
          'In alto: la sua foto e i suoi dati — microchip, numero di passaporto, data di nascita, peso. Sotto, il resto è in sezioni che si aprono con un tocco: appuntamenti, promemoria, visite, ricette e terapie in corso, e i documenti condivisi con lei. Ogni titolo dice quanto c’è dentro.',
          'Una visita mostra perché è venuto il suo animale, che cosa ha trovato il veterinario e che cosa è stato fatto. Una ricetta mostra ogni medicinale, come si somministra, per quanto tempo e fino a quando è valida.',
          '«Stampa la storia clinica» le dà tutta la storia su carta, o in PDF dalla finestra di stampa — utile per un nuovo veterinario, un viaggio o chi si prende cura del suo animale.',
        ],
      },
      {
        id: 'requests', title: 'Chiedere un appuntamento',
        body: [
          'Prema «Richiedi un appuntamento» nella prima pagina o in quella di un animale. Scelga l’animale, indichi il motivo e scelga un giorno preferito e la fascia della giornata che le va bene — mattina, mezzogiorno, sera o qualsiasi ora. Può aggiungere una seconda scelta, nel caso la prima non sia possibile.',
          'È una richiesta, non una prenotazione: la clinica sceglie l’ora esatta e la conferma. Fino ad allora resta in «Le vostre richieste» come «In attesa»; quando rispondono diventa «Fissato» — e l’appuntamento compare insieme agli altri — oppure «Rifiutata».',
          'Finché è in attesa può ritirarla con «Ritira». Può avere fino a cinque richieste in attesa in ogni clinica, per qualsiasi giorno dei prossimi sei mesi.',
          'Per qualcosa di urgente, telefoni alla sua clinica: una richiesta viene letta quando hanno il tempo di leggerla.',
        ],
      },
      {
        id: 'shop', title: 'Ordinare cibo e articoli',
        body: [
          'Se la sua clinica vende articoli tramite il portale, la prima pagina ha il pulsante «Ordina cibo e articoli». Scelga quanti di ciascuno con − e +, lasci se vuole una nota per la clinica e prema «Invia l’ordine».',
          'Ritira l’ordine in clinica e lo paga lì: non si paga nulla online e non le viene spedito nulla. Il prezzo che vede, IVA inclusa, è quello che paga.',
          'I suoi ordini compaiono sotto gli articoli. «In attesa» vuol dire che la clinica non ha ancora risposto; «Pronto da ritirare», che la aspetta; «Completato», che è concluso. Se la clinica non può evaderlo, lo segna «Rifiutata».',
          'Finché un ordine è in attesa può ritirarlo con «Ritira». Si può ordinare anche ciò che non è disponibile: la clinica lo ordina e lei lo ritira lì.',
          'Se ha chiesto gli avvisi sul telefono, viene avvisato quando un ordine è pronto e quando viene rifiutato.',
        ],
      },
      {
        id: 'files', title: 'Documenti e immagini',
        body: [
          'Ciò che il veterinario condivide con lei — un esame, una radiografia, un referto — compare in «Condiviso con lei». Una foto si apre sopra la pagina; una radiografia o una TAC si apre nel visualizzatore, dove può ingrandire e cambiare il contrasto; tutto il resto si apre in una nuova scheda.',
          'La freccia accanto a un file lo salva sul suo dispositivo; uno studio con molte immagini viene salvato in una cartella a sua scelta.',
        ],
      },
      {
        id: 'notifications', title: 'Avvisi sul telefono',
        body: [
          'In «I miei dati» prema «Avvisami su questo dispositivo» e la sua clinica potrà avvisarla quando un appuntamento viene fissato, spostato o annullato, quando viene impostato un promemoria, quando un documento viene condiviso con lei e quando viene scritta una ricetta. Nel messaggio non c’è mai nulla di medico.',
          'Vale per dispositivo: lo attivi su ogni telefono o computer su cui vuole essere avvisato.',
          'Su iPhone o iPad funziona solo dopo aver aggiunto VetPal alla schermata Home: in Safari apra il menu di condivisione, scelga «Aggiungi alla schermata Home», apra VetPal da lì e lo attivi.',
          'Se il browser blocca le notifiche, le consenta nelle sue impostazioni — il lucchetto accanto all’indirizzo — e riprovi.',
        ],
      },
      {
        id: 'install', title: 'VetPal come app',
        body: [
          'Dove il suo browser lo consente, in alto compare il pulsante «Installa l’app»: lo prema e VetPal si apre dalla schermata Home o dal desktop come qualsiasi altra app, senza il browser intorno. Dove non può farlo da solo, il pulsante le spiega come.',
        ],
      },
      {
        id: 'details', title: 'I miei dati',
        body: [
          'In «I miei dati» — o premendo il suo nome in alto — cambia il suo nome e la password. Cambiare la password la disconnette da tutti gli altri dispositivi.',
          'La sua email è mostrata lì ma non si può cambiare: è quella che ha la sua clinica. Chieda a loro di cambiarla e poi acceda con quella nuova.',
          '«Chiudi il mio account» chiude il suo accesso e nient’altro: la storia dei suoi animali resta presso la clinica, e può scegliere di nuovo una password quando vuole.',
        ],
      },
      {
        id: 'language', title: 'Lingua e aspetto',
        body: [
          'La bandiera in alto a destra cambia la lingua: greco, inglese, spagnolo o italiano, qualunque sia la lingua della sua clinica. Accanto sceglie una pagina chiara o scura.',
        ],
      },
      {
        id: 'privacy', title: 'Cosa vede e chi lo vede',
        body: [
          'Lei legge; non può cambiare nulla. Niente di ciò che fa qui cambia i dati della sua clinica.',
          'Le note private del veterinario non sono mai mostrate, né un appuntamento annullato.',
          'Se è cliente di più cliniche, qui le vede tutte, ogni dato sotto la sua clinica — e nessuna clinica vede nulla delle altre.',
          'Per tutto il resto — una domanda su una visita, un medicinale o un conto — si rivolga alla sua clinica: conosce il suo animale.',
        ],
      },
    ],
  },
};
