import { Lang } from './i18n';

/** One numbered part of the terms: its heading and the paragraphs under it. */
export interface TermsSection {
  /** For the address's #fragment, so a part can be linked to. */
  id: string;
  title: string;
  body: string[];
}

/** The terms in one language: when they were last changed, the opening, the parts. */
export interface Terms {
  updated: string;
  intro: string;
  sections: TermsSection[];
}

/**
 * The terms of use, per language — the How to page's own pattern
 * (core/how-to.ts) and for its own reason: this is prose and not interface,
 * so it is written out in each language rather than passed through i18n.t(),
 * which would put eleven paragraphs into three dictionaries as keys.
 *
 * The same parts in the same order in all four, so a clinic reading the Greek
 * and whoever is answering it in English are looking at the same section 7.
 */
export const TERMS: Record<Lang, Terms> = {
  en: {
    updated: 'Last updated: 19 November 2026',
    intro: 'These terms are the agreement between VetPal and the practice that uses it. Opening an account, or working in one a colleague has invited you into, accepts them.',
    sections: [
      {
        id: 'service', title: 'The service',
        body: [
          'VetPal is practice-management software for veterinary clinics, used in a browser: clients and their animals, appointments, clinical visits, medications and prescriptions, hospitalization, stock and the controlled-drugs register, the books, and the portal an animal’s owner reads their own records in.',
          'It keeps records; it is not a medical device and it does not practise veterinary medicine. It diagnoses nothing, prescribes nothing and decides nothing. Every clinical judgement, and everything the law asks of a veterinary surgeon, stays with the vet who makes it.',
        ],
      },
      {
        id: 'account', title: 'Your account',
        body: [
          'An account is a practice. Whoever opens it holds it and may invite colleagues in; everybody invited reads and writes the same records, and whoever holds the account decides who those people are and removes them when they leave.',
          'A sign-in belongs to one person and is not passed round the practice. Keep your password to yourself — it is how VetPal knows who is working — and tell us at once if you think somebody else has it. Changing it signs out every other device.',
          'You are answerable for what is done in your account by anybody you have let into it.',
        ],
      },
      {
        id: 'records', title: 'Your records are yours',
        body: [
          'What you type in — your clients, their animals, your notes, your files — is the practice’s own. VetPal holds it to run the service for you and for nothing else: it is never sold, never used for advertising, and never shown to another practice.',
          'Under data-protection law the practice is the controller of those records and VetPal is the processor acting on its instructions. What it is lawful for the practice to record about its clients, and what it tells them about it, is the practice’s own responsibility.',
          'Records and the files uploaded with them are stored on servers in the European Union. Each practice’s data is kept apart from every other practice’s, and we reach it only to run the service, to fix a fault or where the law requires it.',
        ],
      },
      {
        id: 'portal', title: 'The owners’ portal',
        body: [
          'An animal’s owner can be given a way in to read their own animal’s records, ask for an appointment and be reminded of one. They see their own animals at the practices that list their email address and nothing else, and they cannot change anything the practice has written.',
          'Whether to list an owner’s address, and so to open the portal to them, is the practice’s own decision. Making sure the address belongs to the client it is written on is the practice’s too.',
        ],
      },
      {
        id: 'use', title: 'What you may not do',
        body: [
          'Do not use VetPal unlawfully, or to keep records you have no right to keep.',
          'Do not try to reach another practice’s records or another account, to get round how VetPal decides who may read what, or to break, overload or test the service without being asked to.',
          'Do not copy, resell, rent out or hand on the software, and do not open an account on somebody else’s behalf without telling us.',
          'The messages VetPal sends for you — SMS and email — go to your own clients about their own appointments and their animals’ care. Marketing to people who have not asked for it is not allowed, and a practice that sends it answers for it.',
        ],
      },
      {
        id: 'uptime', title: 'Availability, maintenance and your own copies',
        body: [
          'VetPal is meant to be there all day, every day, and we keep backups of it; we do not promise it will never be down. Maintenance that takes the site off is kept short and, where it can be planned, announced in the app beforehand.',
          'Keep your own copy of anything you cannot be without: every list exports to a file, and the clinical history, the prescriptions and the statements print.',
        ],
      },
      {
        id: 'payment', title: 'Plans, payment and SMS',
        body: [
          'A new account starts with a free trial of 30 days with everything in it. After that the practice chooses a plan: what each one costs, how many colleagues it allows and how much file space it comes with are shown in the app, and prices are quoted without VAT.',
          'Subscriptions are paid in advance, by the month or by the year. A plan can be changed or ended at any time; ending it leaves the account working to the end of the period already paid for, and part of a period is not refunded.',
          'SMS are not part of a subscription. They are bought as a package and spent as messages are sent, and what a message costs is what the network charges us for it.',
          'Prices can change. A change to what a practice already pays is said in the app before the period it applies to, and a practice that does not want it can end its plan.',
        ],
      },
      {
        id: 'ending', title: 'Stopping',
        body: [
          'A practice can stop whenever it likes. When a subscription ends the account stops working: nothing is deleted the moment it does, and the records can still be exported while it is held. Ask us to delete the account and everything in it goes, the files with it.',
          'We can suspend or close an account that is not paid for, that is used against these terms, or that is used unlawfully. Except where the law or an immediate risk says otherwise, we say so first and give time to put it right.',
        ],
      },
      {
        id: 'liability', title: 'What we answer for',
        body: [
          'VetPal is provided as it stands. We run it with reasonable care and we answer for what the law does not allow us to exclude — death or injury we cause, fraud, and anything else of that kind.',
          'Beyond that we do not answer for a clinical decision, for what a practice chooses to record, for what a practice’s own people do in its account, or for lost profit; and what we answer for in money is limited to what that practice paid us for the twelve months before the thing complained of.',
          'Nothing here takes away a right the law gives you and does not allow to be signed away.',
        ],
      },
      {
        id: 'changes', title: 'Changes to these terms',
        body: [
          'These terms change as the service does. A change that matters to a practice is said in the app before it takes effect, and going on using VetPal after that accepts it. The date above is when this page was last changed.',
        ],
      },
      {
        id: 'contact', title: 'Law and getting in touch',
        body: [
          'Greek law applies to these terms, and the courts of Greece have jurisdiction.',
          'Write to us through the contact form, or from inside VetPal under «Help & feedback» — the answer appears on the same page.',
        ],
      },
    ],
  },

  el: {
    updated: 'Τελευταία ενημέρωση: 19 Νοεμβρίου 2026',
    intro: 'Οι όροι αυτοί είναι η συμφωνία ανάμεσα στο VetPal και στο ιατρείο που το χρησιμοποιεί. Ανοίγοντας λογαριασμό, ή δουλεύοντας σε έναν στον οποίο σας κάλεσε συνάδελφος, τους αποδέχεστε.',
    sections: [
      {
        id: 'service', title: 'Η υπηρεσία',
        body: [
          'Το VetPal είναι λογισμικό διαχείρισης κτηνιατρείου που δουλεύει στον browser: πελάτες και τα ζώα τους, ραντεβού, επισκέψεις, φαρμακευτική αγωγή και συνταγές, νοσηλεία, απόθεμα και βιβλίο ναρκωτικών, τα βιβλία, και η πύλη στην οποία ο ιδιοκτήτης ενός ζώου διαβάζει τα δικά του αρχεία.',
          'Κρατά αρχεία· δεν είναι ιατροτεχνολογικό προϊόν και δεν ασκεί κτηνιατρική. Δεν διαγνώσκει, δεν συνταγογραφεί και δεν αποφασίζει τίποτα. Κάθε κλινική κρίση, και ό,τι ζητεί ο νόμος από τον κτηνίατρο, μένει στον κτηνίατρο που την κάνει.',
        ],
      },
      {
        id: 'account', title: 'Ο λογαριασμός σας',
        body: [
          'Ένας λογαριασμός είναι ένα ιατρείο. Όποιος τον ανοίγει τον κατέχει και μπορεί να καλέσει συνεργάτες· όλοι όσοι καλούνται διαβάζουν και γράφουν τα ίδια αρχεία, και όποιος κατέχει τον λογαριασμό αποφασίζει ποιοι είναι αυτοί και τους αφαιρεί όταν φύγουν.',
          'Η πρόσβαση ανήκει σε ένα πρόσωπο και δεν περιφέρεται στο ιατρείο. Κρατήστε τον κωδικό σας για εσάς — έτσι ξέρει το VetPal ποιος δουλεύει — και πείτε μας αμέσως αν νομίζετε ότι τον έχει κάποιος άλλος. Η αλλαγή του αποσυνδέει κάθε άλλη συσκευή.',
          'Ευθύνεστε για ό,τι γίνεται στον λογαριασμό σας από όποιον έχετε βάλει σε αυτόν.',
        ],
      },
      {
        id: 'records', title: 'Τα αρχεία σας είναι δικά σας',
        body: [
          'Ό,τι γράφετε — οι πελάτες σας, τα ζώα τους, οι σημειώσεις σας, τα αρχεία σας — ανήκει στο ιατρείο. Το VetPal τα κρατά για να σας προσφέρει την υπηρεσία και για τίποτε άλλο: δεν πωλούνται ποτέ, δεν χρησιμοποιούνται για διαφήμιση και δεν δείχνονται ποτέ σε άλλο ιατρείο.',
          'Κατά τη νομοθεσία προστασίας δεδομένων, το ιατρείο είναι ο υπεύθυνος επεξεργασίας αυτών των αρχείων και το VetPal ο εκτελών την επεξεργασία κατ’ εντολή του. Τι επιτρέπεται νόμιμα να καταγράφει το ιατρείο για τους πελάτες του, και τι τους ενημερώνει για αυτό, είναι δική του ευθύνη.',
          'Τα αρχεία και τα συνημμένα τους αποθηκεύονται σε διακομιστές στην Ευρωπαϊκή Ένωση. Τα δεδομένα κάθε ιατρείου κρατιούνται χωριστά από κάθε άλλου, και τα προσεγγίζουμε μόνο για να λειτουργήσει η υπηρεσία, για να διορθωθεί μια βλάβη ή όπου το απαιτεί ο νόμος.',
        ],
      },
      {
        id: 'portal', title: 'Η πύλη των ιδιοκτητών',
        body: [
          'Ο ιδιοκτήτης ενός ζώου μπορεί να αποκτήσει πρόσβαση για να διαβάζει τα αρχεία του ζώου του, να ζητά ραντεβού και να του θυμίζεται. Βλέπει τα δικά του ζώα στα ιατρεία που έχουν καταχωρισμένο το email του και τίποτε άλλο, και δεν μπορεί να αλλάξει ό,τι έχει γράψει το ιατρείο.',
          'Αν θα καταχωριστεί η διεύθυνση ενός ιδιοκτήτη, και άρα θα του ανοίξει η πύλη, είναι απόφαση του ιατρείου. Το ίδιο και η βεβαιότητα ότι η διεύθυνση ανήκει στον πελάτη στην καρτέλα του οποίου γράφεται.',
        ],
      },
      {
        id: 'use', title: 'Τι δεν επιτρέπεται',
        body: [
          'Μην χρησιμοποιείτε το VetPal παράνομα ή για να κρατάτε αρχεία που δεν έχετε δικαίωμα να κρατάτε.',
          'Μην επιχειρείτε να φτάσετε στα αρχεία άλλου ιατρείου ή σε άλλον λογαριασμό, να παρακάμψετε τον τρόπο με τον οποίο το VetPal αποφασίζει ποιος διαβάζει τι, ή να σπάσετε, να υπερφορτώσετε ή να δοκιμάσετε την υπηρεσία χωρίς να σας έχει ζητηθεί.',
          'Μην αντιγράφετε, μεταπωλείτε, εκμισθώνετε ή παραχωρείτε το λογισμικό, και μην ανοίγετε λογαριασμό για λογαριασμό άλλου χωρίς να μας το πείτε.',
          'Τα μηνύματα που στέλνει το VetPal για εσάς — SMS και email — πηγαίνουν στους δικούς σας πελάτες για τα δικά τους ραντεβού και τη φροντίδα των ζώων τους. Η προώθηση σε όσους δεν τη ζήτησαν δεν επιτρέπεται, και το ιατρείο που τη στέλνει ευθύνεται για αυτήν.',
        ],
      },
      {
        id: 'uptime', title: 'Διαθεσιμότητα, συντήρηση και τα δικά σας αντίγραφα',
        body: [
          'Το VetPal προορίζεται να είναι διαθέσιμο όλη μέρα, κάθε μέρα, και κρατάμε αντίγραφα ασφαλείας· δεν υποσχόμαστε ότι δεν θα πέσει ποτέ. Η συντήρηση που κατεβάζει τον ιστότοπο κρατά λίγο και, όπου μπορεί να προγραμματιστεί, ανακοινώνεται στην εφαρμογή εκ των προτέρων.',
          'Κρατήστε δικό σας αντίγραφο ό,τι δεν μπορείτε να χάσετε: κάθε λίστα εξάγεται σε αρχείο, και το ιατρικό ιστορικό, οι συνταγές και οι δηλώσεις τυπώνονται.',
        ],
      },
      {
        id: 'payment', title: 'Πλάνα, πληρωμή και SMS',
        body: [
          'Κάθε νέος λογαριασμός ξεκινά με δωρεάν δοκιμή 30 ημερών με όλα μέσα. Έπειτα το ιατρείο διαλέγει πλάνο: τι κοστίζει το καθένα, πόσους συνεργάτες επιτρέπει και πόσο χώρο αρχείων έχει φαίνονται στην εφαρμογή, και οι τιμές δίνονται χωρίς ΦΠΑ.',
          'Οι συνδρομές προπληρώνονται, μηνιαία ή ετήσια. Το πλάνο αλλάζει ή διακόπτεται οποτεδήποτε· η διακοπή αφήνει τον λογαριασμό να δουλεύει μέχρι το τέλος της περιόδου που έχει πληρωθεί, και μέρος περιόδου δεν επιστρέφεται.',
          'Τα SMS δεν περιλαμβάνονται στη συνδρομή. Αγοράζονται ως πακέτο και ξοδεύονται όπως στέλνονται τα μηνύματα, και το κόστος ενός μηνύματος είναι ό,τι μας χρεώνει για αυτό το δίκτυο.',
          'Οι τιμές μπορούν να αλλάξουν. Αλλαγή σε ό,τι πληρώνει ήδη ένα ιατρείο ανακοινώνεται στην εφαρμογή πριν από την περίοδο που αφορά, και το ιατρείο που δεν τη θέλει μπορεί να διακόψει το πλάνο του.',
        ],
      },
      {
        id: 'ending', title: 'Διακοπή',
        body: [
          'Το ιατρείο μπορεί να σταματήσει όποτε θέλει. Όταν λήξει η συνδρομή, ο λογαριασμός σταματά να δουλεύει: τίποτα δεν διαγράφεται την ίδια στιγμή, και τα αρχεία εξάγονται όσο κρατιέται. Αν μας ζητήσετε να διαγραφεί ο λογαριασμός, φεύγουν όλα, μαζί και τα συνημμένα.',
          'Μπορούμε να αναστείλουμε ή να κλείσουμε λογαριασμό που δεν πληρώνεται, που χρησιμοποιείται κατά παράβαση αυτών των όρων ή που χρησιμοποιείται παράνομα. Εκτός όπου ο νόμος ή άμεσος κίνδυνος λέει αλλιώς, το λέμε πρώτα και δίνουμε χρόνο να διορθωθεί.',
        ],
      },
      {
        id: 'liability', title: 'Για τι ευθυνόμαστε',
        body: [
          'Το VetPal παρέχεται ως έχει. Το λειτουργούμε με εύλογη επιμέλεια και ευθυνόμαστε για ό,τι ο νόμος δεν μας επιτρέπει να εξαιρέσουμε — θάνατο ή σωματική βλάβη που προκαλούμε, απάτη, και κάθε άλλο παρόμοιο.',
          'Πέρα από αυτά δεν ευθυνόμαστε για κλινική απόφαση, για ό,τι επιλέγει να καταγράψει ένα ιατρείο, για ό,τι κάνουν οι δικοί του άνθρωποι στον λογαριασμό του, ούτε για διαφυγόντα κέρδη· και η χρηματική μας ευθύνη περιορίζεται σε ό,τι μας πλήρωσε το ιατρείο για τους δώδεκα μήνες πριν από το γεγονός.',
          'Τίποτα εδώ δεν αφαιρεί δικαίωμα που σας δίνει ο νόμος και δεν επιτρέπει να παραιτηθείτε από αυτό.',
        ],
      },
      {
        id: 'changes', title: 'Αλλαγές στους όρους',
        body: [
          'Οι όροι αλλάζουν όπως αλλάζει η υπηρεσία. Αλλαγή που έχει σημασία για ένα ιατρείο ανακοινώνεται στην εφαρμογή πριν ισχύσει, και η συνέχιση της χρήσης του VetPal μετά από αυτό την αποδέχεται. Η ημερομηνία πιο πάνω είναι η τελευταία αλλαγή της σελίδας.',
        ],
      },
      {
        id: 'contact', title: 'Δίκαιο και επικοινωνία',
        body: [
          'Στους όρους αυτούς εφαρμόζεται το ελληνικό δίκαιο, και αρμόδια είναι τα ελληνικά δικαστήρια.',
          'Γράψτε μας από τη φόρμα επικοινωνίας, ή μέσα από το VetPal στο «Βοήθεια & σχόλια» — η απάντηση εμφανίζεται στην ίδια σελίδα.',
        ],
      },
    ],
  },

  es: {
    updated: 'Última actualización: 19 de noviembre de 2026',
    intro: 'Estas condiciones son el acuerdo entre VetPal y la clínica que lo utiliza. Al abrir una cuenta, o al trabajar en una a la que le ha invitado un colega, las acepta.',
    sections: [
      {
        id: 'service', title: 'El servicio',
        body: [
          'VetPal es un programa de gestión para clínicas veterinarias que se usa en el navegador: clientes y sus animales, citas, visitas clínicas, medicación y recetas, hospitalización, existencias y el libro de estupefacientes, la contabilidad, y el portal en el que el propietario de un animal lee sus propios registros.',
          'Guarda registros; no es un producto sanitario y no ejerce la veterinaria. No diagnostica, no prescribe y no decide nada. Cada juicio clínico, y todo lo que la ley exige al veterinario, sigue siendo del veterinario que lo hace.',
        ],
      },
      {
        id: 'account', title: 'Su cuenta',
        body: [
          'Una cuenta es una clínica. Quien la abre es su titular y puede invitar a colegas; todos los invitados leen y escriben los mismos registros, y el titular decide quiénes son y los retira cuando se van.',
          'Un acceso pertenece a una persona y no se pasa de mano en mano. Guarde su contraseña — así sabe VetPal quién trabaja — y díganoslo en seguida si cree que la tiene otra persona. Cambiarla cierra la sesión en todos los demás dispositivos.',
          'Usted responde de lo que se haga en su cuenta por cualquiera a quien haya dado acceso.',
        ],
      },
      {
        id: 'records', title: 'Sus registros son suyos',
        body: [
          'Lo que escribe — sus clientes, sus animales, sus notas, sus archivos — es de la clínica. VetPal lo guarda para prestarle el servicio y para nada más: nunca se vende, nunca se usa para publicidad y nunca se muestra a otra clínica.',
          'Según la normativa de protección de datos, la clínica es la responsable del tratamiento de esos registros y VetPal el encargado que actúa según sus instrucciones. Lo que la clínica puede registrar legalmente sobre sus clientes, y lo que les informa al respecto, es responsabilidad suya.',
          'Los registros y los archivos que se suben con ellos se almacenan en servidores de la Unión Europea. Los datos de cada clínica se mantienen separados de los de las demás, y solo accedemos a ellos para que el servicio funcione, para arreglar una avería o cuando la ley lo exige.',
        ],
      },
      {
        id: 'portal', title: 'El portal de los propietarios',
        body: [
          'Al propietario de un animal se le puede dar acceso para leer los registros de su animal, pedir cita y recibir recordatorios. Ve sus propios animales en las clínicas que tienen anotada su dirección de correo electrónico y nada más, y no puede cambiar nada de lo que ha escrito la clínica.',
          'Anotar o no la dirección de un propietario, y con ello abrirle el portal, es decisión de la clínica. También lo es asegurarse de que la dirección pertenece al cliente en cuya ficha se escribe.',
        ],
      },
      {
        id: 'use', title: 'Lo que no se permite',
        body: [
          'No use VetPal de forma ilícita ni para guardar registros que no tiene derecho a guardar.',
          'No intente llegar a los registros de otra clínica ni a otra cuenta, sortear la forma en que VetPal decide quién lee qué, ni romper, sobrecargar o poner a prueba el servicio sin que se le haya pedido.',
          'No copie, revenda, alquile ni ceda el programa, y no abra una cuenta en nombre de otra persona sin decírnoslo.',
          'Los mensajes que VetPal envía por usted — SMS y correo electrónico — van a sus propios clientes sobre sus propias citas y el cuidado de sus animales. No se permite la publicidad a quien no la ha pedido, y la clínica que la envía responde de ella.',
        ],
      },
      {
        id: 'uptime', title: 'Disponibilidad, mantenimiento y sus propias copias',
        body: [
          'VetPal está pensado para estar disponible todo el día, todos los días, y guardamos copias de seguridad; no prometemos que nunca se caiga. El mantenimiento que deja el sitio fuera de servicio se mantiene corto y, cuando puede planificarse, se anuncia antes en la aplicación.',
          'Guarde su propia copia de lo que no pueda perder: cada lista se exporta a un archivo, y el historial clínico, las recetas y las declaraciones se imprimen.',
        ],
      },
      {
        id: 'payment', title: 'Planes, pago y SMS',
        body: [
          'Una cuenta nueva empieza con una prueba gratuita de 30 días con todo incluido. Después la clínica elige un plan: lo que cuesta cada uno, cuántos colegas permite y cuánto espacio de archivos trae se muestran en la aplicación, y los precios se indican sin IVA.',
          'Las suscripciones se pagan por adelantado, por meses o por años. El plan se puede cambiar o terminar en cualquier momento; al terminarlo la cuenta sigue funcionando hasta el final del periodo ya pagado, y no se devuelve parte de un periodo.',
          'Los SMS no forman parte de la suscripción. Se compran como paquete y se gastan a medida que se envían los mensajes, y lo que cuesta un mensaje es lo que nos cobra por él la red.',
          'Los precios pueden cambiar. Un cambio en lo que ya paga una clínica se anuncia en la aplicación antes del periodo al que se aplica, y la clínica que no lo quiera puede terminar su plan.',
        ],
      },
      {
        id: 'ending', title: 'Baja',
        body: [
          'Una clínica puede dejarlo cuando quiera. Cuando termina la suscripción la cuenta deja de funcionar: no se borra nada en ese momento, y los registros todavía se pueden exportar mientras se conserva. Si nos pide que borremos la cuenta, se va todo, también los archivos.',
          'Podemos suspender o cerrar una cuenta que no se paga, que se usa contra estas condiciones o que se usa de forma ilícita. Salvo cuando la ley o un riesgo inmediato digan otra cosa, lo decimos antes y damos tiempo para arreglarlo.',
        ],
      },
      {
        id: 'liability', title: 'De qué respondemos',
        body: [
          'VetPal se presta tal como está. Lo mantenemos con una diligencia razonable y respondemos de lo que la ley no nos permite excluir — la muerte o las lesiones que causemos, el fraude y cualquier otra cosa de ese orden.',
          'Más allá de eso no respondemos de una decisión clínica, de lo que una clínica decida registrar, de lo que hagan sus propias personas en su cuenta, ni del lucro cesante; y nuestra responsabilidad económica se limita a lo que esa clínica nos haya pagado en los doce meses anteriores al hecho.',
          'Nada de aquí le quita un derecho que la ley le da y no permite renunciar.',
        ],
      },
      {
        id: 'changes', title: 'Cambios en estas condiciones',
        body: [
          'Estas condiciones cambian como cambia el servicio. Un cambio que importe a una clínica se anuncia en la aplicación antes de aplicarse, y seguir usando VetPal después lo acepta. La fecha de arriba es la última vez que cambió esta página.',
        ],
      },
      {
        id: 'contact', title: 'Ley y contacto',
        body: [
          'A estas condiciones se aplica la ley griega, y los tribunales de Grecia son los competentes.',
          'Escríbanos desde el formulario de contacto, o desde dentro de VetPal en «Ayuda y comentarios» — la respuesta aparece en la misma página.',
        ],
      },
    ],
  },

  it: {
    updated: 'Ultimo aggiornamento: 19 novembre 2026',
    intro: 'Queste condizioni sono l’accordo tra VetPal e la clinica che lo usa. Aprendo un account, o lavorando in uno in cui l’ha invitata un collega, le accetta.',
    sections: [
      {
        id: 'service', title: 'Il servizio',
        body: [
          'VetPal è un programma di gestione per cliniche veterinarie che si usa nel browser: clienti e i loro animali, appuntamenti, visite cliniche, terapie e ricette, degenza, magazzino e registro degli stupefacenti, la contabilità, e il portale in cui il proprietario di un animale legge i propri dati.',
          'Tiene i dati; non è un dispositivo medico e non esercita la medicina veterinaria. Non diagnostica, non prescrive e non decide nulla. Ogni giudizio clinico, e tutto ciò che la legge chiede al veterinario, resta del veterinario che lo formula.',
        ],
      },
      {
        id: 'account', title: 'Il suo account',
        body: [
          'Un account è una clinica. Chi lo apre ne è il titolare e può invitare colleghi; tutti gli invitati leggono e scrivono gli stessi dati, e il titolare decide chi sono e li rimuove quando se ne vanno.',
          'Un accesso appartiene a una persona e non si passa di mano in clinica. Tenga per sé la password — è così che VetPal sa chi sta lavorando — e ce lo dica subito se pensa che qualcun altro la conosca. Cambiarla disconnette ogni altro dispositivo.',
          'Risponde di ciò che viene fatto nel suo account da chiunque lei vi abbia ammesso.',
        ],
      },
      {
        id: 'records', title: 'I suoi dati sono suoi',
        body: [
          'Ciò che scrive — i suoi clienti, i loro animali, le sue note, i suoi file — è della clinica. VetPal li conserva per erogarle il servizio e per nient’altro: non vengono mai venduti, mai usati per pubblicità e mai mostrati a un’altra clinica.',
          'Secondo la normativa sulla protezione dei dati la clinica è il titolare del trattamento di quei dati e VetPal il responsabile che agisce su sue istruzioni. Ciò che la clinica può legittimamente registrare sui propri clienti, e ciò che a loro comunica al riguardo, è responsabilità della clinica.',
          'I dati e i file caricati con essi sono conservati su server nell’Unione Europea. I dati di ogni clinica sono tenuti separati da quelli di ogni altra, e li raggiungiamo solo per far funzionare il servizio, per riparare un guasto o dove la legge lo richiede.',
        ],
      },
      {
        id: 'portal', title: 'Il portale dei proprietari',
        body: [
          'Al proprietario di un animale si può dare un accesso per leggere i dati del proprio animale, chiedere un appuntamento ed esserne avvisato. Vede i propri animali nelle cliniche che hanno annotato il suo indirizzo email e nient’altro, e non può modificare nulla di quanto ha scritto la clinica.',
          'Se annotare l’indirizzo di un proprietario, e così aprirgli il portale, è una decisione della clinica. Lo è anche accertarsi che l’indirizzo appartenga al cliente sulla cui scheda è scritto.',
        ],
      },
      {
        id: 'use', title: 'Cosa non è consentito',
        body: [
          'Non usi VetPal in modo illecito né per tenere dati che non ha diritto di tenere.',
          'Non tenti di raggiungere i dati di un’altra clinica o un altro account, di aggirare il modo in cui VetPal decide chi legge cosa, né di rompere, sovraccaricare o mettere alla prova il servizio senza che le sia stato chiesto.',
          'Non copi, rivenda, noleggi o ceda il programma, e non apra un account per conto di altri senza dircelo.',
          'I messaggi che VetPal invia per lei — SMS ed email — vanno ai suoi clienti, sui loro appuntamenti e sulla cura dei loro animali. La pubblicità a chi non l’ha chiesta non è consentita, e la clinica che la invia ne risponde.',
        ],
      },
      {
        id: 'uptime', title: 'Disponibilità, manutenzione e le sue copie',
        body: [
          'VetPal è fatto per esserci tutto il giorno, ogni giorno, e ne conserviamo copie di sicurezza; non promettiamo che non sarà mai fuori servizio. La manutenzione che spegne il sito è tenuta breve e, dove può essere pianificata, è annunciata prima nell’applicazione.',
          'Tenga una copia sua di ciò di cui non può fare a meno: ogni elenco si esporta in un file, e lo storico clinico, le ricette e le dichiarazioni si stampano.',
        ],
      },
      {
        id: 'payment', title: 'Piani, pagamento e SMS',
        body: [
          'Un account nuovo comincia con una prova gratuita di 30 giorni con tutto incluso. Poi la clinica sceglie un piano: quanto costa ciascuno, quanti colleghi consente e quanto spazio per i file comprende sono indicati nell’applicazione, e i prezzi sono al netto dell’IVA.',
          'Gli abbonamenti si pagano in anticipo, al mese o all’anno. Il piano si può cambiare o interrompere in qualsiasi momento; interrompendolo l’account resta attivo fino alla fine del periodo già pagato, e una parte di periodo non viene rimborsata.',
          'Gli SMS non fanno parte dell’abbonamento. Si acquistano a pacchetto e si consumano man mano che i messaggi partono, e quanto costa un messaggio è quanto ce lo fa pagare la rete.',
          'I prezzi possono cambiare. Una variazione di quanto una clinica già paga è annunciata nell’applicazione prima del periodo cui si applica, e la clinica che non la vuole può interrompere il proprio piano.',
        ],
      },
      {
        id: 'ending', title: 'Interruzione',
        body: [
          'Una clinica può smettere quando vuole. Alla fine dell’abbonamento l’account smette di funzionare: non viene cancellato nulla in quel momento, e i dati si possono ancora esportare finché è conservato. Se ci chiede di cancellare l’account, va via tutto, file compresi.',
          'Possiamo sospendere o chiudere un account non pagato, usato contro queste condizioni o usato in modo illecito. Salvo dove la legge o un rischio immediato dicano altrimenti, lo diciamo prima e diamo tempo per rimediare.',
        ],
      },
      {
        id: 'liability', title: 'Di cosa rispondiamo',
        body: [
          'VetPal è fornito così com’è. Lo gestiamo con ragionevole diligenza e rispondiamo di ciò che la legge non ci consente di escludere — la morte o le lesioni che causiamo, la frode e ogni altra cosa di quell’ordine.',
          'Oltre a questo non rispondiamo di una decisione clinica, di ciò che una clinica sceglie di registrare, di ciò che le sue persone fanno nel suo account, né del mancato guadagno; e la nostra responsabilità in denaro è limitata a quanto quella clinica ci ha pagato nei dodici mesi precedenti il fatto.',
          'Nulla di quanto qui scritto le toglie un diritto che la legge le dà e a cui non consente di rinunciare.',
        ],
      },
      {
        id: 'changes', title: 'Modifiche a queste condizioni',
        body: [
          'Queste condizioni cambiano come cambia il servizio. Una modifica che conta per una clinica è annunciata nell’applicazione prima di avere effetto, e continuare a usare VetPal dopo di allora la accetta. La data in alto è l’ultima volta che questa pagina è cambiata.',
        ],
      },
      {
        id: 'contact', title: 'Legge e contatti',
        body: [
          'A queste condizioni si applica la legge greca, e sono competenti i tribunali della Grecia.',
          'Ci scriva dal modulo di contatto, o da dentro VetPal in «Aiuto e commenti» — la risposta appare sulla stessa pagina.',
        ],
      },
    ],
  },
};
