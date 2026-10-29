import { Lang } from './i18n';

/** One topic of the How to page: what it's for, the steps, tips, and screenshots. */
export interface HowToSection {
  id: string;
  title: string;
  intro: string;
  steps: string[];
  tips?: string[];
  /** Screenshot names in public/how-to (without language and extension) with their captions. */
  shots: { name: string; caption: string; wide?: boolean }[];
}

/**
 * Bumped whenever the screenshots are retaken: the files are copied by the
 * build without content hashes, so their links carry this instead.
 */
export const HOW_TO_SHOTS_VERSION = 4;

/** Greek screenshots for the Greek guide; the others show the English interface. */
export function shotUrl(lang: Lang, name: string): string {
  return `how-to/${lang === 'el' ? 'el' : 'en'}-${name}.webp?v=${HOW_TO_SHOTS_VERSION}`;
}

/** The guide, per language (same sections, same order, same screenshots). */
export const HOW_TO: Record<Lang, HowToSection[]> = {
  en: [
    {
      id: 'start', title: 'Getting around',
      intro: 'VetPal opens on the dashboard. Everything else is in the menu at the top; on a phone or small screen it folds into the ☰ button.',
      steps: [
        'Calendar: the week\'s appointments, by vet.',
        'Owners, Patients, Vets, Appointments and Reminders: the clinic\'s lists. Click a record\'s name or code (or the pencil icon) to open its card, a linked record\'s name (a patient\'s owner) to open that one, and + New to add one.',
        'Species and Breeds: the reference lists used on patients.',
        'Materials: stock, batches and the controlled-drugs register.',
        'Import: bring in clients, pets and more from another program or from Excel.',
        'pet.gov.gr ↗ (top right): the National Companion Animal Registry\'s sign-in for vets, in a new tab.',
        'How to: this guide. The flag at the top right changes the language (English, Spanish, Italian, Greek).',
        'Help & feedback: write to us about a problem, an idea or a question; the answer appears on the same page.',
      ],
      tips: [
        'Visits (clinical history) and medications are opened from their patient, so they aren\'t in the menu.',
        'Each account is a clinic of its own: no other account can see or change its records or files. A new one is made with Create an account on the sign-in page, and starts empty but for the standard species and breeds.',
        'Your name at the top right opens your Profile: change your name, your email (with your current password), your password — which signs you out on every other device — and the language VetPal opens in wherever you sign in.',
      ],
      shots: [{ name: 'dashboard', caption: 'The dashboard: record counts, notifications, stock alerts and upcoming appointments.' }],
    },
    {
      id: 'dashboard', title: 'The dashboard',
      intro: 'A summary of what needs attention today.',
      steps: [
        'Tell the owners: two buttons that write to every owner due and not told yet — see Telling the owners below.',
        'Notifications: reminders due in the next 7 days (vaccines, deworming, check-ups). Red is today, amber within 2 days; 2/5 is the reminder\'s place in its series. The Vet column is the vet the reminder names.',
        'All vets, beside the date: choose a doctor and the notifications, the upcoming appointments and the two Tell the owners buttons hold only theirs — that doctor\'s appointments and the reminders that name them. All vets brings the whole clinic back. The record counts, the stock and the space are the clinic\'s and never change with it.',
        'Low stock: materials at or below their minimum stock. Click one to update it.',
        'Expiring batches: lots with stock left that expire within 60 days; already expired lots are red.',
        'Upcoming appointments: the next scheduled ones. Choose another date at the top right to see what was due then.',
      ],
      shots: [{ name: 'dashboard-stock', caption: 'Stock alerts: what to order, and lots to use first or throw away.' }],
    },
    {
      id: 'calendar', title: 'Appointments and the calendar',
      intro: 'Book, move and resize appointments on the weekly calendar.',
      steps: [
        'Open Calendar. Use ‹ Today › or the date box to change week, and the vet list to see one vet only.',
        'Click an empty slot to book an appointment at that time, or use + New appointment.',
        'In the form choose the patient (type part of its name or its owner\'s), the vet, the times and the reason, then Save.',
        'Drag a scheduled appointment to move it; drag its bottom edge to make it longer or shorter.',
        'Click an appointment to edit it or change its status (Completed, Cancelled, No-show).',
        'On a saved appointment\'s card, Open in Calendar opens the week it belongs to — useful when you got there from a patient or a list.',
      ],
      tips: ['Only scheduled appointments that haven\'t started yet can be deleted; the others are kept as the clinic\'s record.'],
      shots: [
        { name: 'calendar', caption: 'The weekly calendar.' },
        { name: 'appointment-new', caption: 'A new appointment: only valid times are offered.' },
      ],
    },
    {
      id: 'patients', title: 'Owners and patients',
      intro: 'Each patient belongs to an owner. A patient\'s card brings together everything about the animal.',
      steps: [
        'Open Owners or Patients and use Search… — patients can also be found by their owner\'s name.',
        'Click + New to add one. For a new pet of an existing owner, open the owner and use + Add under Patients.',
        'Open a patient to see the card: details and photo at the top (Add photo / Change photo), then current medications, files, appointments, visits, reminders and medications.',
        'The card comes in parts, each under its own headline and all folded to begin with: Details (the record\'s own fields), Health, Registry details, Files, Appointments, Clinical History, Reminders and Medications. Click a headline to open that part, and again to fold it away; it says how many records — or filled-in details — it holds, and next time the card opens the way you left it. A new record opens with Details already open.',
        'Each list on the card has + Add, which fills in the patient for you.',
        'In the list, Colour shows each animal\'s colour and Sterilized the date it was done, – if it is not.',
        'For what the National Companion Animal Registry asks for, see pet.gov.gr below.',
      ],
      shots: [
        { name: 'patients', caption: 'The patients list.' },
        { name: 'patient', caption: 'A patient\'s card.' },
        { name: 'patient-related', caption: 'Further down: the patient\'s appointments and visits.' },
      ],
    },
    {
      id: 'pet-gov', title: 'The National Companion Animal Registry (pet.gov.gr)',
      intro: 'VetPal keeps everything the registry records about an animal and its owner, ready to copy. The registry allows no connection with other programs, so nothing is sent automatically: you copy and paste.',
      steps: [
        'On the patient\'s card fill in the registry details: the colour and the microchip with the animal\'s own details at the top, under Health the last rabies vaccination, a serious disease, hereditary conditions and the date of death, and under Registry details the passport number, the mother\'s microchip, mutilated, special features and special status. Fields appear only when they apply: the sterilization date when Sterilized is Yes, the ΕΦΑΓΥΖΣ sample date and code when it is No; the last test for a serious disease and the antibody titre for leishmaniasis; the approval number for a breeding animal.',
        'On the owner\'s card: VAT number, mobile and landline; under Address the address (street and number), the municipality and the postal code.',
        'Open the patient and unfold For pet.gov.gr (under current medications). It lists everything in the registry\'s order; what is missing is marked, with a link to add it.',
        'Click pet.gov.gr ↗ (in the menu, or in the summary) and sign in with TAXISnet. Search by the owner\'s VAT number or the microchip, or register a new animal.',
        'Copy each detail with the button beside it, or everything with Copy all. Type the owner\'s VAT number first: their name, father\'s name and ID come from the tax registry.',
      ],
      tips: [
        'Dates can\'t be in the future or before the date of birth, and the date of birth can\'t be after them: the calendar greys out the days that aren\'t allowed.',
        'The registry has no links to one animal and no way to bring data from it into VetPal: an existing clinic\'s patients come in with Import, from its previous program.',
      ],
      shots: [],
    },
    {
      id: 'visits', title: 'Visits and the materials used',
      intro: 'A visit (clinical history entry) records the complaint, diagnosis and treatment — and the materials used, which update the stock.',
      steps: [
        'On the patient\'s card, under Clinical History, click + Add (from an appointment\'s page it links the visit to that appointment too).',
        'Fill in the date, the weight in kg if you weighed the animal, complaint, diagnosis, treatment and notes.',
        'Under Materials used click + Add material: choose the material, its lot (only that material\'s lots are offered) and the quantity.',
        'Save. The visit and its materials are saved together: if a row is refused (for example an expired lot), nothing is saved and the problem is shown.',
      ],
      tips: ['The lot number stays on the visit — useful for the pet passport and for recalls.', 'Removing a material row and saving puts it back in stock.'],
      shots: [
        { name: 'visit', caption: 'A visit.' },
        { name: 'visit-materials', caption: 'Materials used in the visit, with their lots.' },
      ],
    },
    {
      id: 'weight', title: 'Weight and the weight chart',
      intro: 'Each visit can record the animal\'s weight; the patient\'s card draws them as a chart over time.',
      steps: [
        'In the visit form type the weight in Weight (kg), with up to two decimals: 12.5 or 12,5 are both fine and are saved as 12.50. Leave it empty if the animal wasn\'t weighed.',
        'The box takes numbers only: letters and other characters are ignored as you type.',
        'On the patient\'s card, in the Clinical History heading, click Weight chart. The chart opens over the page: one point per weighing, the dates to scale, the values written on the points.',
        'Click the download button at the top right of the chart to save it as a PNG picture (sharp enough to print or attach to an email). Esc or a click outside closes it.',
      ],
      tips: [
        'Visits without a weight are left out of the chart; Weight chart is greyed out until at least one visit has a weight.',
        'The weight axis starts near the animal\'s weights, not at zero, so a change of a few hundred grams is visible. With many weighings only the first, last, lightest and heaviest values are written; the exact values are in the Clinical History list below.',
      ],
      shots: [],
    },
    {
      id: 'medications', title: 'Medications at home',
      intro: 'What the animal takes at home: medicine, dose, how often, how and until when. These don\'t change the stock.',
      steps: [
        'On the patient\'s card, in Current medications, click + Add (or + Add under Medications further down, or on a visit\'s page).',
        'Fill in the medicine, dose (e.g. 0.5 ml), frequency (e.g. twice a day), route, start and — if it ends — until when. Empty means ongoing.',
        'Save. Current medications on the card lists what the animal takes today; the full history stays in the Medications list.',
      ],
      shots: [
        { name: 'patient-files', caption: 'Current medications at the top of the card, then the files.' },
        { name: 'medication-new', caption: 'A new medication.' },
      ],
    },
    {
      id: 'files', title: 'Files and DICOM images',
      intro: 'Lab results, letters, photos and imaging are kept with the patient (and optionally a visit).',
      steps: [
        'In Files choose the type and, if you like, the document date, then drop files on the box or click it to choose them (PDF, JPEG, PNG, WebP, DICOM).',
        'Pictures open in a viewer with a download button; PDFs open in a new tab.',
        'DICOM images from the X-ray or ultrasound machine: drop the .dcm files, or click Choose a DICOM folder and pick the exported folder — other files in it are skipped.',
        'A study shows as one row with a DICOM badge. Click its title to open it in the viewer.',
        'In the viewer: Contrast (drag up/down for brightness, left/right for contrast), Move, Measure (drag between two points; in mm when the image records its size), + / − or the mouse wheel to zoom, Fit to screen, Invert, Reset. Use the numbers on the left to change image, ← → for frames, Esc to close.',
      ],
      tips: ['Images in JPEG 2000 or JPEG-LS can\'t be shown yet: the viewer says so and offers the file to download.'],
      shots: [{ name: 'viewer', caption: 'The DICOM viewer with a measurement (example image).' }],
    },
    {
      id: 'reminders', title: 'Reminders',
      intro: 'Reminders bring vaccines, deworming and check-ups to the dashboard in time.',
      steps: [
        'Open Reminders and click + New (or + Add on the patient\'s card).',
        'Choose the patient, a title and the first date; a vet as well, if the reminder is theirs.',
        'For a repeating reminder set how often (days, months and/or years) and, if you like, the number of times or an end date.',
        'Save. Each date shows on the dashboard from 7 days before it.',
      ],
      shots: [
        { name: 'reminders', caption: 'The reminders.' },
        { name: 'reminder-new', caption: 'A new reminder repeating every year.' },
      ],
    },
    {
      id: 'notify', title: 'Telling the owners',
      intro: 'VetPal tells an animal\'s owner about an appointment or a reminder by SMS or by email — one at a time, or everyone due that day at once.',
      steps: [
        'On the dashboard every notification and every upcoming appointment has two small buttons, SMS and email. Click one and that owner is told about that one thing. On the calendar the same two buttons sit on the appointment\'s card.',
        'Once an owner has been told, the button becomes a ✓ — the time is in its tooltip — with Resend beside it, so the same message is never sent again by accident.',
        'A way that can never reach the owner has no button at all: no SMS button for an owner with no Greek or Cypriot mobile number, no email button for one with no email. A button held back only by the clock — the day has passed — is greyed out and says so.',
        'Tell the owners, at the top of the dashboard, writes to everyone at once: one message per owner not told yet — the appointments of the day shown and the reminders due in the next 5 days. Each button says how many messages that is before you press it, and asks once more.',
        'Tick Write the other way… and the owners that channel can\'t reach are written to the other way; the numbers on the two buttons change with the box.',
        'Cancelling an appointment, or deleting one, offers to tell the owner that it is off — By SMS, By email, or both. The boxes start empty and only the ways that can still reach that owner are offered.',
      ],
      tips: [
        'Only an owner who has already been told about the appointment is asked about when it is called off: there is no point telling them it is off if they never heard it was on.',
        'Nothing goes out about something already past — an appointment once its time has come, a reminder after its day.',
        'SMS go to Greek and Cypriot mobile numbers (69… and eight digits more, or 9… and seven, with or without 30 / 357). Keep the mobile in Phone and the landline in Landline: a landline can\'t be texted.',
        'Each SMS comes off the ones you have ordered (Profile → SMS) and the message says how many are left; email costs nothing. If they run out part-way through, the rest are left unsent and VetPal says so.',
        'No message actually leaves yet: VetPal counts it and marks the row with the time it was sent. When the service is connected, the same buttons will send it.',
      ],
      shots: [
        { name: 'notify', caption: 'Tell the owners, and the ticks on the rows already told.' },
        { name: 'notify-off', caption: 'Cancelling an appointment: tell the owner it is off.' },
      ],
    },
    {
      id: 'materials', title: 'Materials, stock and batches',
      intro: 'Vaccines, medicines, consumables and food, with their stock and lots.',
      steps: [
        'Open Materials ▾ → Materials and click + New: name, category, unit (doses, ml…), stock and minimum stock. The dashboard warns when the stock falls to the minimum (0: never).',
        'When a delivery arrives, open Materials ▾ → Batches → + New: material, lot number, expiry date, date received and quantity received. The stock goes up by itself.',
        'Stock goes down when the material is used in a visit, and back up if that use is removed.',
        'After a stock count, correct In stock on the material directly.',
      ],
      tips: ['Deleting a batch (for example an expired one thrown away) takes what was left of it out of stock.'],
      shots: [
        { name: 'menu-materials', caption: 'The Materials menu.', wide: true },
        { name: 'materials', caption: 'Materials with their stock and minimum.' },
        { name: 'batches', caption: 'Batches by expiry date.' },
      ],
    },
    {
      id: 'register', title: 'Controlled drugs register',
      intro: 'Every controlled drug received and used, with lot, patient and owner — kept by VetPal from batches and visits.',
      steps: [
        'Give materials such as ketamine or butorphanol the category Controlled drug.',
        'Open Materials ▾ → Controlled drugs register. It shows the current month; change the dates at the top.',
        'Received batches show as +, uses in visits as −; the current stock of each is below.',
        'Click Print for a paper copy (the menu is left out).',
      ],
      shots: [{ name: 'register', caption: 'The controlled drugs register.' }],
    },
    {
      id: 'import', title: 'Importing from another program',
      intro: 'Moving to VetPal from other software, or bringing in lists kept in Excel: import CSV or Excel files, one or many at a time.',
      steps: [
        'In your previous program export the clients, their pets and, if you like, appointments, visits and medications as CSV or Excel.',
        'Open Import and drop the files on the box, or click it to choose them. Choose a folder takes a whole export folder; files other than CSV and Excel are skipped. A zip works too: the CSV and Excel files in it are read.',
        'For each file VetPal suggests the list it fills (Owners, Patients…) and which field each column is. Click Matching to check or change it: choose a field, or Skip for columns you don\'t need. Fields marked * are required.',
        'Click Import. The files are imported in order — owners before their pets, pets before their visits — and for each one you see how many rows were added, updated or unchanged, and which lines were not imported and why.',
        'Starting from scratch? Under Templates download an empty Excel file for the list you need, fill it in and import it: its columns are matched by themselves. Under Examples the same files come with a few made-up records, to see how they should be filled in.',
        'To take everything out of VetPal — as a backup, to open in Excel, or to move to another VetPal — click Export everything (.zip) at the bottom of Import. The zip has one Excel file per list (owners, patients, vets, appointments, visits, medications), numbered in import order; drop the zip on Import and its files import back by themselves, keeping their codes.',
      ],
      tips: [
        'Remember this matching as… keeps the matching: the next file from the same program is matched the same way.',
        'Pets are linked to their owner by the owner\'s name (or code), species and breeds by name. When two animals share a name, an appointments or visits file also needs a column with the owner\'s name.',
        'Importing the same file again adds nothing: a row with a code updates that record, and one without a code updates the same pet (same name and owner) or owner (same name and phone, VAT number or email). A code that VetPal already uses for someone else is refused, so nothing is overwritten.',
        'Lines with problems (an invalid VAT number, an unknown owner…) are left out and listed; the rest are imported. Fix them and import the file again.',
        'Dates are written as YYYY-MM-DD (2026-10-21, with a time 2026-10-21 10:30), as in the example files; dates such as 21/10/2026 from other programs are understood too.',
        'A visits file can bring the weight too: a column called Weight, kg or Βάρος is matched to Weight (kg) by itself.',
      ],
      shots: [
        { name: 'import', caption: 'Import: drop files or a folder, or download a template.' },
        { name: 'import-matching', caption: 'Two files ready to import, with the matching of the first one open.' },
      ],
    },
    {
      id: 'account', title: 'Your account: plan, space and SMS',
      intro: 'Your name at the top right opens Profile: your details, your password, the language VetPal opens in, and what your account has.',
      steps: [
        'Your details: your name or the clinic\'s. The email you sign in with is not changed here — write to us and we change it for you.',
        'Password: your current one, then the new one twice. At least 10 characters with upper and lower case and a number, and not a password that has turned up in a known leak. Changing it signs you out on every other device.',
        'Language: the language VetPal opens in on any device you sign in on.',
        'Space: how much your files take of what you have. Drag Room for your files to take on more, in blocks of 50 GB — the plan, the extra space and the monthly rate follow the slider, so what it costs is plain before you save, and you are asked once more.',
        'SMS: how many you have left to send, and the packages to order (100, 500 or 1000). They are not part of the plan and the ones you don\'t send never expire.',
        'What you pay: what the period running comes to if nothing changes. See every period → opens them all, each with its plan, its space and its SMS.',
      ],
      tips: [
        'A charging period starts the day a plan is entered and lasts a month — not a calendar month. The plan is charged whole, your space counts for as long as you have it, and SMS fall in the period you order them.',
        'Prices are without VAT and nothing is charged automatically: we get in touch first.',
        'Space you have taken on and SMS you have ordered can\'t be given back from here — write to us and we take them off.',
        'When the space is full no more files can be uploaded; the dashboard warns you before that, with a link to ask for more.',
      ],
      shots: [
        { name: 'account', caption: 'Space, with the monthly rate following the slider.' },
        { name: 'bills', caption: 'What you pay: every charging period.' },
      ],
    },
    {
      id: 'tips', title: 'Good to know',
      intro: 'A few things that work the same everywhere.',
      steps: [
        'Save takes you back to where you came from; Cancel leaves without saving.',
        'What VetPal has just done shows in a bar under the menu, naming the record («Appointment A001 created.»): green when it was done, red when it was refused. It goes away by itself, or at once with its × button.',
        'Before anything is deleted VetPal asks, naming the record and listing what goes with it (an owner takes their pets, a pet its appointments and files…).',
        'A species or breed entered twice ("Dog" and "Doggy")? Open the one to remove and under Merge choose the other: its patients (and a species\' breeds) move there, then it is deleted.',
        'Lists: click a column title to sort, use the search box to filter; links in the Related column open the record\'s appointments, visits and so on.',
        'When a new version of VetPal is ready, a bar appears at the top and it loads at your next page change.',
        'While VetPal is being worked on you see a maintenance page instead of your records; nothing is lost and it comes back by itself.',
        'Dates in lists, the dashboard, the register and import files are shown as YYYY-MM-DD (2026-10-21). In date boxes choose the day on the little calendar, or type it (2026-10-21 or 21/10/2026).',
      ],
      shots: [],
    },
  ],

  el: [
    {
      id: 'start', title: 'Πρώτα βήματα',
      intro: 'Το VetPal ανοίγει στον Πίνακα ελέγχου. Όλα τα υπόλοιπα βρίσκονται στο μενού επάνω· σε κινητό ή μικρή οθόνη συμπτύσσεται στο κουμπί ☰.',
      steps: [
        'Ημερολόγιο: τα ραντεβού της εβδομάδας, ανά κτηνίατρο.',
        'Ιδιοκτήτες, Ασθενείς, Κτηνίατροι, Ραντεβού και Υπενθυμίσεις: οι λίστες της κλινικής. Κάντε κλικ στο όνομα ή στον κωδικό μιας εγγραφής (ή στο μολύβι) για να ανοίξετε την καρτέλα της, στο όνομα μιας συνδεδεμένης εγγραφής (τον ιδιοκτήτη ενός ασθενούς) για να ανοίξετε εκείνη, και στο + Νέα εγγραφή για να προσθέσετε.',
        'Είδη και Ράτσες: οι λίστες αναφοράς για τους ασθενείς.',
        'Υλικά: απόθεμα, παρτίδες και το βιβλίο ελεγχόμενων φαρμάκων.',
        'Εισαγωγή: φέρτε πελάτες, ζώα και άλλα από άλλο πρόγραμμα ή από Excel.',
        'pet.gov.gr ↗ (επάνω δεξιά): η είσοδος κτηνιάτρων του Εθνικού Μητρώου Ζώων Συντροφιάς, σε νέα καρτέλα.',
        'Οδηγίες: αυτός ο οδηγός. Η σημαία επάνω δεξιά αλλάζει τη γλώσσα (Αγγλικά, Ισπανικά, Ιταλικά, Ελληνικά).',
        'Βοήθεια & σχόλια: γράψτε μας για ένα πρόβλημα, μια ιδέα ή μια ερώτηση· η απάντηση εμφανίζεται στην ίδια σελίδα.',
      ],
      tips: [
        'Οι επισκέψεις (ιατρικό ιστορικό) και η φαρμακευτική αγωγή ανοίγουν από τον ασθενή, γι\' αυτό δεν είναι στο μενού.',
        'Κάθε λογαριασμός είναι ένα ξεχωριστό ιατρείο: κανένας άλλος λογαριασμός δεν βλέπει ούτε αλλάζει τις εγγραφές ή τα αρχεία του. Νέος λογαριασμός δημιουργείται με το Δημιουργήστε λογαριασμό στη σελίδα σύνδεσης και ξεκινά άδειος, με μόνο τα συνηθισμένα είδη και ράτσες.',
        'Το όνομά σας επάνω δεξιά ανοίγει το Προφίλ: αλλάξτε το όνομα, το email (με τον τρέχοντα κωδικό), τον κωδικό — που σας αποσυνδέει από κάθε άλλη συσκευή — και τη γλώσσα στην οποία ανοίγει το VetPal όπου κι αν συνδεθείτε.',
      ],
      shots: [{ name: 'dashboard', caption: 'Ο πίνακας ελέγχου: πλήθος εγγραφών, ειδοποιήσεις, απόθεμα και επερχόμενα ραντεβού.' }],
    },
    {
      id: 'dashboard', title: 'Ο πίνακας ελέγχου',
      intro: 'Μια σύνοψη όσων χρειάζονται προσοχή σήμερα.',
      steps: [
        'Ενημέρωση ιδιοκτητών: δύο κουμπιά που γράφουν σε κάθε ιδιοκτήτη που δεν έχει ενημερωθεί — δείτε την Ενημέρωση ιδιοκτητών παρακάτω.',
        'Ειδοποιήσεις: υπενθυμίσεις των επόμενων 7 ημερών (εμβόλια, αποπαρασιτώσεις, επανέλεγχοι). Κόκκινο είναι σήμερα, πορτοκαλί μέσα σε 2 μέρες· το 2/5 δείχνει τη σειρά της στις επαναλήψεις. Η στήλη Κτηνίατρος δείχνει τον κτηνίατρο της υπενθύμισης.',
        'Όλοι οι κτηνίατροι, δίπλα στην ημερομηνία: επιλέξτε έναν κτηνίατρο και οι ειδοποιήσεις, τα επερχόμενα ραντεβού και τα δύο κουμπιά Ενημέρωση ιδιοκτητών δείχνουν μόνο τα δικά του — τα ραντεβού του και τις υπενθυμίσεις που τον ορίζουν. Το Όλοι οι κτηνίατροι επαναφέρει όλο το ιατρείο. Τα πλήθη των εγγραφών, το απόθεμα και ο χώρος είναι του ιατρείου και δεν αλλάζουν με αυτό.',
        'Χαμηλό απόθεμα: υλικά στο ελάχιστο απόθεμα ή κάτω από αυτό. Κάντε κλικ για να το ενημερώσετε.',
        'Παρτίδες που λήγουν: παρτίδες με υπόλοιπο που λήγουν μέσα σε 60 ημέρες· όσες έχουν ήδη λήξει είναι κόκκινες.',
        'Επερχόμενα ραντεβού: τα επόμενα προγραμματισμένα. Επιλέξτε άλλη ημερομηνία επάνω δεξιά για να δείτε τι ίσχυε τότε.',
      ],
      shots: [{ name: 'dashboard-stock', caption: 'Ειδοποιήσεις αποθέματος: τι να παραγγείλετε και ποιες παρτίδες να χρησιμοποιήσετε πρώτες ή να πετάξετε.' }],
    },
    {
      id: 'calendar', title: 'Ραντεβού και ημερολόγιο',
      intro: 'Κλείστε, μετακινήστε και αλλάξτε τη διάρκεια των ραντεβού στο εβδομαδιαίο ημερολόγιο.',
      steps: [
        'Ανοίξτε το Ημερολόγιο. Με τα ‹ Σήμερα › ή το πεδίο ημερομηνίας αλλάζετε εβδομάδα, και με τη λίστα κτηνιάτρων βλέπετε έναν μόνο.',
        'Κάντε κλικ σε κενό διάστημα για ραντεβού εκείνη την ώρα, ή πατήστε + Νέο ραντεβού.',
        'Στη φόρμα επιλέξτε τον ασθενή (γράψτε μέρος του ονόματός του ή του ιδιοκτήτη), τον κτηνίατρο, τις ώρες και την αιτία, και πατήστε Αποθήκευση.',
        'Σύρετε ένα προγραμματισμένο ραντεβού για να το μετακινήσετε· σύρετε την κάτω άκρη του για να αλλάξετε τη διάρκεια.',
        'Κάντε κλικ σε ένα ραντεβού για επεξεργασία ή αλλαγή κατάστασης (Ολοκληρώθηκε, Ακυρώθηκε, Δεν προσήλθε).',
        'Στην καρτέλα ενός αποθηκευμένου ραντεβού, το Άνοιγμα στο ημερολόγιο ανοίγει την εβδομάδα στην οποία ανήκει — χρήσιμο όταν ήρθατε από έναν ασθενή ή μια λίστα.',
      ],
      tips: ['Διαγράφονται μόνο προγραμματισμένα ραντεβού που δεν έχουν αρχίσει· τα υπόλοιπα μένουν ως αρχείο της κλινικής.'],
      shots: [
        { name: 'calendar', caption: 'Το εβδομαδιαίο ημερολόγιο.' },
        { name: 'appointment-new', caption: 'Νέο ραντεβού: προσφέρονται μόνο έγκυρες ώρες.' },
      ],
    },
    {
      id: 'patients', title: 'Ιδιοκτήτες και ασθενείς',
      intro: 'Κάθε ασθενής ανήκει σε έναν ιδιοκτήτη. Η καρτέλα του ασθενή συγκεντρώνει όλα όσα αφορούν το ζώο.',
      steps: [
        'Ανοίξτε Ιδιοκτήτες ή Ασθενείς και χρησιμοποιήστε την Αναζήτηση… — οι ασθενείς βρίσκονται και με το όνομα του ιδιοκτήτη.',
        'Πατήστε + Νέα εγγραφή για προσθήκη. Για νέο ζώο υπάρχοντος ιδιοκτήτη, ανοίξτε τον ιδιοκτήτη και πατήστε + Προσθήκη στους Ασθενείς.',
        'Ανοίξτε έναν ασθενή για την καρτέλα του: στοιχεία και φωτογραφία επάνω (Προσθήκη / Αλλαγή φωτογραφίας), μετά τρέχουσα αγωγή, αρχεία, ραντεβού, επισκέψεις, υπενθυμίσεις και φαρμακευτική αγωγή.',
        'Η καρτέλα χωρίζεται σε ενότητες, η καθεμιά με τον τίτλο της και όλες διπλωμένες στην αρχή: Στοιχεία (τα πεδία της εγγραφής), Υγεία, Στοιχεία μητρώου, Αρχεία, Ραντεβού, Ιατρικό ιστορικό, Υπενθυμίσεις και Φαρμακευτική αγωγή. Πατήστε έναν τίτλο για να ανοίξετε την ενότητα και ξανά για να τη διπλώσετε· δείχνει πόσες εγγραφές — ή συμπληρωμένα στοιχεία — έχει, και την επόμενη φορά η καρτέλα ανοίγει όπως την αφήσατε. Σε νέα εγγραφή τα Στοιχεία είναι ήδη ανοιχτά.',
        'Κάθε λίστα της καρτέλας έχει + Προσθήκη, που συμπληρώνει μόνο του τον ασθενή.',
        'Στη λίστα, το Χρώμα δείχνει το χρώμα κάθε ζώου και το Στειρωμένο την ημερομηνία στείρωσης, – αν δεν είναι στειρωμένο.',
        'Για όσα ζητά το Εθνικό Μητρώο Ζώων Συντροφιάς, δείτε την ενότητα pet.gov.gr παρακάτω.',
      ],
      shots: [
        { name: 'patients', caption: 'Η λίστα ασθενών.' },
        { name: 'patient', caption: 'Η καρτέλα ενός ασθενή.' },
        { name: 'patient-related', caption: 'Πιο κάτω: τα ραντεβού και οι επισκέψεις του ασθενή.' },
      ],
    },
    {
      id: 'pet-gov', title: 'Εθνικό Μητρώο Ζώων Συντροφιάς (pet.gov.gr)',
      intro: 'Το VetPal κρατά όλα όσα καταγράφει το Μητρώο για το ζώο και τον ιδιοκτήτη του, έτοιμα για αντιγραφή. Το Μητρώο δεν επιτρέπει σύνδεση με άλλα προγράμματα, οπότε τίποτα δεν στέλνεται αυτόματα: αντιγράφετε και επικολλάτε.',
      steps: [
        'Στην καρτέλα του ασθενή συμπληρώστε τα στοιχεία του Μητρώου: το χρώμα και το μικροτσίπ επάνω, με τα στοιχεία του ζώου, στην Υγεία το τελευταίο αντιλυσσικό, σοβαρό νόσημα, κληρονομικές παθήσεις και ημερομηνία θανάτου, και στα Στοιχεία μητρώου τον αριθμό διαβατηρίου, το μικροτσίπ μητέρας, ακρωτηριασμένο, ειδικά χαρακτηριστικά και ειδική ιδιότητα. Τα πεδία εμφανίζονται μόνο όταν ισχύουν: η ημερομηνία στείρωσης όταν το Στειρωμένο είναι Ναι, η ημερομηνία και ο κωδικός δείγματος ΕΦΑΓΥΖΣ όταν είναι Όχι· η τελευταία εξέταση για σοβαρό νόσημα και ο τίτλος αντισωμάτων για λεϊσμανίωση· ο αριθμός έγκρισης για ζώο εκτροφής.',
        'Στην καρτέλα του ιδιοκτήτη: ΑΦΜ, κινητό και σταθερό τηλέφωνο· στη Διεύθυνση η διεύθυνση (οδός και αριθμός), ο Δήμος και το Τ.Κ.',
        'Ανοίξτε τον ασθενή και ξεδιπλώστε το Για το pet.gov.gr (κάτω από την τρέχουσα αγωγή). Δείχνει όλα τα στοιχεία με τη σειρά του Μητρώου· όσα λείπουν σημειώνονται, με σύνδεσμο για να τα προσθέσετε.',
        'Πατήστε pet.gov.gr ↗ (στο μενού ή στη σύνοψη) και συνδεθείτε με TAXISnet. Αναζητήστε με το ΑΦΜ του ιδιοκτήτη ή το μικροτσίπ, ή καταχωρίστε νέο ζώο.',
        'Αντιγράψτε κάθε στοιχείο με το κουμπί δίπλα του, ή όλα μαζί με την Αντιγραφή όλων. Βάλτε πρώτα το ΑΦΜ του ιδιοκτήτη: όνομα, πατρώνυμο και ταυτότητα έρχονται από το φορολογικό μητρώο.',
      ],
      tips: [
        'Οι ημερομηνίες δεν μπορούν να είναι στο μέλλον ή πριν τη γέννηση, ούτε η γέννηση μετά από αυτές: το ημερολόγιο δείχνει γκρι τις μέρες που δεν επιτρέπονται.',
        'Το Μητρώο δεν έχει συνδέσμους προς συγκεκριμένο ζώο ούτε τρόπο να φέρετε δεδομένα από αυτό στο VetPal: οι ασθενείς ενός ιατρείου έρχονται με την Εισαγωγή, από το προηγούμενο πρόγραμμά του.',
      ],
      shots: [],
    },
    {
      id: 'visits', title: 'Επισκέψεις και υλικά που χρησιμοποιήθηκαν',
      intro: 'Η επίσκεψη (ιατρικό ιστορικό) καταγράφει ενόχληση, διάγνωση και θεραπεία — και τα υλικά που χρησιμοποιήθηκαν, που ενημερώνουν το απόθεμα.',
      steps: [
        'Στην καρτέλα του ασθενή, στο Ιατρικό ιστορικό, πατήστε + Προσθήκη (από τη σελίδα ενός ραντεβού η επίσκεψη συνδέεται και με αυτό).',
        'Συμπληρώστε ημερομηνία, το βάρος σε kg αν ζυγίσατε το ζώο, ενόχληση, διάγνωση, θεραπεία και σημειώσεις.',
        'Στα Υλικά που χρησιμοποιήθηκαν πατήστε + Προσθήκη υλικού: επιλέξτε υλικό, παρτίδα (εμφανίζονται μόνο του συγκεκριμένου υλικού) και ποσότητα.',
        'Πατήστε Αποθήκευση. Η επίσκεψη και τα υλικά αποθηκεύονται μαζί: αν μια γραμμή απορριφθεί (π.χ. ληγμένη παρτίδα), δεν αποθηκεύεται τίποτα και εμφανίζεται το πρόβλημα.',
      ],
      tips: ['Ο αριθμός παρτίδας μένει στην επίσκεψη — χρήσιμο για το διαβατήριο του ζώου και τις ανακλήσεις.', 'Αν αφαιρέσετε μια γραμμή υλικού και αποθηκεύσετε, η ποσότητα επιστρέφει στο απόθεμα.'],
      shots: [
        { name: 'visit', caption: 'Μια επίσκεψη.' },
        { name: 'visit-materials', caption: 'Τα υλικά της επίσκεψης με τις παρτίδες τους.' },
      ],
    },
    {
      id: 'weight', title: 'Βάρος και διάγραμμα βάρους',
      intro: 'Κάθε επίσκεψη μπορεί να καταγράφει το βάρος του ζώου· η καρτέλα του ασθενή το δείχνει σε διάγραμμα στον χρόνο.',
      steps: [
        'Στη φόρμα της επίσκεψης γράψτε το βάρος στο Βάρος (kg), με έως δύο δεκαδικά: και το 12.5 και το 12,5 γίνονται δεκτά και αποθηκεύονται ως 12.50. Αφήστε το κενό αν το ζώο δεν ζυγίστηκε.',
        'Το πεδίο δέχεται μόνο αριθμούς: γράμματα και άλλοι χαρακτήρες αγνοούνται καθώς πληκτρολογείτε.',
        'Στην καρτέλα του ασθενή, στην επικεφαλίδα Ιατρικό ιστορικό, πατήστε Διάγραμμα βάρους. Το διάγραμμα ανοίγει πάνω από τη σελίδα: ένα σημείο για κάθε ζύγισμα, οι ημερομηνίες σε κλίμακα, οι τιμές γραμμένες στα σημεία.',
        'Πατήστε το κουμπί λήψης επάνω δεξιά για να το αποθηκεύσετε ως εικόνα PNG (αρκετά καθαρή για εκτύπωση ή email). Το Esc ή ένα κλικ έξω το κλείνει.',
      ],
      tips: [
        'Οι επισκέψεις χωρίς βάρος δεν μπαίνουν στο διάγραμμα· το Διάγραμμα βάρους είναι ανενεργό μέχρι να έχει βάρος τουλάχιστον μία επίσκεψη.',
        'Ο άξονας του βάρους ξεκινά κοντά στα βάρη του ζώου, όχι από το μηδέν, ώστε να φαίνεται και μια αλλαγή λίγων γραμμαρίων. Με πολλά ζυγίσματα γράφονται μόνο η πρώτη, η τελευταία, η μικρότερη και η μεγαλύτερη τιμή· όλες οι τιμές είναι στη λίστα του Ιατρικού ιστορικού από κάτω.',
      ],
      shots: [],
    },
    {
      id: 'medications', title: 'Φαρμακευτική αγωγή στο σπίτι',
      intro: 'Τι παίρνει το ζώο στο σπίτι: φάρμακο, δόση, συχνότητα, οδός και μέχρι πότε. Δεν αλλάζει το απόθεμα.',
      steps: [
        'Στην καρτέλα του ασθενή, στην Τρέχουσα αγωγή, πατήστε + Προσθήκη (ή + Προσθήκη στη Φαρμακευτική αγωγή πιο κάτω, ή στη σελίδα μιας επίσκεψης).',
        'Συμπληρώστε φάρμακο, δόση (π.χ. 0,5 ml), συχνότητα (π.χ. δύο φορές τη μέρα), οδό, έναρξη και — αν τελειώνει — έως πότε. Κενό σημαίνει ότι συνεχίζεται.',
        'Πατήστε Αποθήκευση. Η Τρέχουσα αγωγή δείχνει τι παίρνει το ζώο σήμερα· το πλήρες ιστορικό μένει στη λίστα Φαρμακευτική αγωγή.',
      ],
      shots: [
        { name: 'patient-files', caption: 'Η τρέχουσα αγωγή στην αρχή της καρτέλας, και μετά τα αρχεία.' },
        { name: 'medication-new', caption: 'Νέο φάρμακο αγωγής.' },
      ],
    },
    {
      id: 'files', title: 'Αρχεία και εικόνες DICOM',
      intro: 'Εργαστηριακά, επιστολές, φωτογραφίες και απεικονίσεις φυλάσσονται στον ασθενή (και προαιρετικά σε μια επίσκεψη).',
      steps: [
        'Στα Αρχεία επιλέξτε τύπο και, αν θέλετε, ημερομηνία εγγράφου, και αφήστε τα αρχεία στο πλαίσιο ή κάντε κλικ για επιλογή (PDF, JPEG, PNG, WebP, DICOM).',
        'Οι φωτογραφίες ανοίγουν σε προβολή με κουμπί λήψης· τα PDF σε νέα καρτέλα.',
        'Εικόνες DICOM από το ακτινολογικό ή τον υπέρηχο: αφήστε τα αρχεία .dcm, ή πατήστε Επιλογή φακέλου DICOM και διαλέξτε τον φάκελο εξαγωγής — τα άλλα αρχεία του παραλείπονται.',
        'Μια μελέτη εμφανίζεται ως μία γραμμή με την ένδειξη DICOM. Κάντε κλικ στον τίτλο για να ανοίξει στο πρόγραμμα προβολής.',
        'Στο πρόγραμμα προβολής: Αντίθεση (σύρετε πάνω/κάτω για φωτεινότητα, αριστερά/δεξιά για αντίθεση), Μετακίνηση, Μέτρηση (σύρετε από σημείο σε σημείο· σε mm όταν η εικόνα έχει το μέγεθός της), + / − ή ροδέλα για μεγέθυνση, Προσαρμογή στην οθόνη, Αντιστροφή, Επαναφορά. Οι αριθμοί αριστερά αλλάζουν εικόνα, τα ← → καρέ, το Esc κλείνει.',
      ],
      tips: ['Εικόνες σε JPEG 2000 ή JPEG-LS δεν εμφανίζονται ακόμη: το πρόγραμμα το αναφέρει και προσφέρει λήψη του αρχείου.'],
      shots: [{ name: 'viewer', caption: 'Το πρόγραμμα προβολής DICOM με μια μέτρηση (εικόνα παραδείγματος).' }],
    },
    {
      id: 'reminders', title: 'Υπενθυμίσεις',
      intro: 'Οι υπενθυμίσεις φέρνουν εγκαίρως στον πίνακα ελέγχου εμβόλια, αποπαρασιτώσεις και επανελέγχους.',
      steps: [
        'Ανοίξτε τις Υπενθυμίσεις και πατήστε + Νέα εγγραφή (ή + Προσθήκη στην καρτέλα του ασθενή).',
        'Επιλέξτε ασθενή, τίτλο και πρώτη ημερομηνία· και κτηνίατρο, αν η υπενθύμιση είναι δική του.',
        'Για επανάληψη ορίστε κάθε πόσο (ημέρες, μήνες ή/και έτη) και, αν θέλετε, αριθμό επαναλήψεων ή ημερομηνία λήξης.',
        'Πατήστε Αποθήκευση. Κάθε ημερομηνία εμφανίζεται στον πίνακα ελέγχου από 7 ημέρες πριν.',
      ],
      shots: [
        { name: 'reminders', caption: 'Οι υπενθυμίσεις.' },
        { name: 'reminder-new', caption: 'Νέα υπενθύμιση που επαναλαμβάνεται κάθε χρόνο.' },
      ],
    },
    {
      id: 'notify', title: 'Ενημέρωση ιδιοκτητών',
      intro: 'Το VetPal ενημερώνει τον ιδιοκτήτη του ζώου για ένα ραντεβού ή μια υπενθύμιση με SMS ή με email — έναν κάθε φορά, ή όλους μαζί για την ημέρα.',
      steps: [
        'Στον πίνακα ελέγχου κάθε υπενθύμιση και κάθε επόμενο ραντεβού έχουν δύο μικρά κουμπιά, SMS και email. Πατήστε ένα και ο ιδιοκτήτης ενημερώνεται γι’ αυτό και μόνο. Στο ημερολόγιο τα ίδια δύο κουμπιά βρίσκονται πάνω στην κάρτα του ραντεβού.',
        'Μόλις ο ιδιοκτήτης ενημερωθεί, το κουμπί γίνεται ✓ — η ώρα φαίνεται στη βοήθεια — με το Ξανά δίπλα του, ώστε το ίδιο μήνυμα να μη σταλεί δεύτερη φορά κατά λάθος.',
        'Όταν ένας τρόπος δεν φτάνει ποτέ στον ιδιοκτήτη, δεν εμφανίζεται καθόλου κουμπί: χωρίς ελληνικό ή κυπριακό κινητό δεν υπάρχει κουμπί SMS, χωρίς email δεν υπάρχει κουμπί email. Το κουμπί που το εμποδίζει μόνο η ώρα — η ημέρα πέρασε — είναι ανενεργό και το λέει.',
        'Η Ενημέρωση ιδιοκτητών, στην κορυφή του πίνακα ελέγχου, γράφει σε όλους μαζί: ένα μήνυμα για κάθε ιδιοκτήτη που δεν έχει ενημερωθεί — τα ραντεβού της ημέρας που βλέπετε και οι υπενθυμίσεις των επόμενων 5 ημερών. Κάθε κουμπί λέει πόσα μηνύματα είναι αυτά πριν το πατήσετε, και ρωτά μία φορά ακόμα.',
        'Τσεκάρετε το Με τον άλλο τρόπο… και σε όσους ιδιοκτήτες δεν φτάνει αυτός ο τρόπος γράφουμε με τον άλλο· οι αριθμοί στα δύο κουμπιά αλλάζουν μαζί με το κουτάκι.',
        'Όταν ακυρώνετε ή διαγράφετε ένα ραντεβού, το VetPal προτείνει να ενημερωθεί ο ιδιοκτήτης ότι ακυρώνεται — Με SMS, Με email ή και τα δύο. Τα κουτάκια είναι αρχικά κενά και προσφέρονται μόνο οι τρόποι που φτάνουν ακόμα σ’ αυτόν.',
      ],
      tips: [
        'Για την ακύρωση ρωτάμε μόνο όταν ο ιδιοκτήτης έχει ήδη ενημερωθεί για το ραντεβού: δεν έχει νόημα να του πούμε ότι ακυρώνεται, αν δεν έμαθε ποτέ ότι είχε οριστεί.',
        'Δεν στέλνεται τίποτα για κάτι που έχει περάσει — ένα ραντεβού μόλις φτάσει η ώρα του, μια υπενθύμιση μετά την ημέρα της.',
        'Τα SMS πάνε σε ελληνικά και κυπριακά κινητά (69… και άλλα οκτώ ψηφία, ή 9… και άλλα επτά, με ή χωρίς το 30 / 357). Κρατήστε το κινητό στο Τηλέφωνο και το σταθερό στο Σταθερό τηλέφωνο: σε σταθερό δεν στέλνεται SMS.',
        'Κάθε SMS αφαιρείται από όσα έχετε παραγγείλει (Προφίλ → SMS) και το μήνυμα λέει πόσα μένουν· το email δεν κοστίζει. Αν τελειώσουν στη μέση, τα υπόλοιπα δεν στέλνονται και το VetPal σας το λέει.',
        'Κανένα μήνυμα δεν φεύγει ακόμα στην πραγματικότητα: το VetPal το μετρά και σημειώνει την ώρα στην εγγραφή. Μόλις συνδεθεί η υπηρεσία, τα ίδια κουμπιά θα το στέλνουν.',
      ],
      shots: [
        { name: 'notify', caption: 'Η Ενημέρωση ιδιοκτητών και τα ✓ στις γραμμές που ενημερώθηκαν.' },
        { name: 'notify-off', caption: 'Ακύρωση ραντεβού: ενημέρωση του ιδιοκτήτη ότι ακυρώνεται.' },
      ],
    },
    {
      id: 'materials', title: 'Υλικά, απόθεμα και παρτίδες',
      intro: 'Εμβόλια, φάρμακα, αναλώσιμα και τροφές, με το απόθεμα και τις παρτίδες τους.',
      steps: [
        'Ανοίξτε Υλικά ▾ → Υλικά και πατήστε + Νέα εγγραφή: όνομα, κατηγορία, μονάδα (δόσεις, ml…), απόθεμα και ελάχιστο απόθεμα. Ο πίνακας ελέγχου ειδοποιεί όταν το απόθεμα φτάσει στο ελάχιστο (0: ποτέ).',
        'Όταν έρθει παραγγελία, ανοίξτε Υλικά ▾ → Παρτίδες → + Νέα εγγραφή: υλικό, αριθμός παρτίδας, ημερομηνία λήξης, παραλαβή και ποσότητα. Το απόθεμα αυξάνεται μόνο του.',
        'Το απόθεμα μειώνεται όταν το υλικό χρησιμοποιείται σε επίσκεψη, και επιστρέφει αν η χρήση αφαιρεθεί.',
        'Μετά από καταμέτρηση, διορθώστε το Απόθεμα απευθείας στο υλικό.',
      ],
      tips: ['Η διαγραφή μιας παρτίδας (π.χ. ληγμένης που πετάχτηκε) αφαιρεί από το απόθεμα ό,τι είχε απομείνει.'],
      shots: [
        { name: 'menu-materials', caption: 'Το μενού Υλικά.', wide: true },
        { name: 'materials', caption: 'Τα υλικά με το απόθεμα και το ελάχιστο.' },
        { name: 'batches', caption: 'Οι παρτίδες κατά ημερομηνία λήξης.' },
      ],
    },
    {
      id: 'register', title: 'Βιβλίο ελεγχόμενων φαρμάκων',
      intro: 'Κάθε ελεγχόμενο φάρμακο που παραλήφθηκε ή χρησιμοποιήθηκε, με παρτίδα, ασθενή και ιδιοκτήτη — το τηρεί το VetPal από τις παρτίδες και τις επισκέψεις.',
      steps: [
        'Δώστε σε υλικά όπως κεταμίνη ή βουτορφανόλη την κατηγορία Ελεγχόμενο φάρμακο.',
        'Ανοίξτε Υλικά ▾ → Βιβλίο ελεγχόμενων φαρμάκων. Δείχνει τον τρέχοντα μήνα· αλλάξτε τις ημερομηνίες επάνω.',
        'Οι παραλαβές εμφανίζονται με +, οι χρήσεις σε επισκέψεις με −· από κάτω το τρέχον απόθεμα του καθενός.',
        'Πατήστε Εκτύπωση για αντίγραφο σε χαρτί (χωρίς το μενού).',
      ],
      shots: [{ name: 'register', caption: 'Το βιβλίο ελεγχόμενων φαρμάκων.' }],
    },
    {
      id: 'import', title: 'Εισαγωγή από άλλο πρόγραμμα',
      intro: 'Μεταφορά στο VetPal από άλλο πρόγραμμα ή λίστες που κρατάτε σε Excel: εισαγάγετε αρχεία CSV ή Excel, ένα ή πολλά μαζί.',
      steps: [
        'Από το προηγούμενο πρόγραμμα εξαγάγετε τους πελάτες, τα ζώα τους και, αν θέλετε, ραντεβού, επισκέψεις και φαρμακευτική αγωγή σε CSV ή Excel.',
        'Ανοίξτε την Εισαγωγή και αφήστε τα αρχεία στο πλαίσιο ή κάντε κλικ για να τα επιλέξετε. Η Επιλογή φακέλου παίρνει έναν ολόκληρο φάκελο εξαγωγής· όσα αρχεία δεν είναι CSV ή Excel παραλείπονται. Γίνεται δεκτό και ένα zip: διαβάζονται τα αρχεία CSV και Excel που περιέχει.',
        'Για κάθε αρχείο το VetPal προτείνει τη λίστα που συμπληρώνει (Ιδιοκτήτες, Ασθενείς…) και ποιο πεδίο είναι κάθε στήλη. Πατήστε Αντιστοίχιση για να το ελέγξετε ή να το αλλάξετε: διαλέξτε πεδίο ή Παράλειψη για στήλες που δεν χρειάζεστε. Τα πεδία με * είναι υποχρεωτικά.',
        'Πατήστε Εισαγωγή. Τα αρχεία εισάγονται με σειρά — οι ιδιοκτήτες πριν από τα ζώα τους, τα ζώα πριν από τις επισκέψεις — και για το καθένα βλέπετε πόσες γραμμές προστέθηκαν, ενημερώθηκαν ή έμειναν ίδιες, και ποιες γραμμές δεν εισήχθησαν και γιατί.',
        'Ξεκινάτε από την αρχή; Στα Πρότυπα κατεβάστε ένα κενό αρχείο Excel για τη λίστα που θέλετε, συμπληρώστε το και εισαγάγετέ το: οι στήλες του αντιστοιχίζονται μόνες τους. Στα Παραδείγματα τα ίδια αρχεία έχουν λίγες φανταστικές εγγραφές, για να δείτε πώς συμπληρώνονται.',
        'Για να πάρετε όλα τα δεδομένα από το VetPal — ως αντίγραφο ασφαλείας, για να τα ανοίξετε στο Excel ή για μεταφορά σε άλλο VetPal — πατήστε Εξαγωγή όλων (.zip) στο κάτω μέρος της Εισαγωγής. Το zip έχει ένα αρχείο Excel για κάθε λίστα (ιδιοκτήτες, ασθενείς, κτηνίατροι, ραντεβού, επισκέψεις, φαρμακευτική αγωγή), αριθμημένα με τη σειρά εισαγωγής· αφήστε το zip στην Εισαγωγή και τα αρχεία του εισάγονται ξανά μόνα τους, με τους ίδιους κωδικούς.',
      ],
      tips: [
        'Η Αποθήκευση αντιστοίχισης ως… κρατά την αντιστοίχιση: το επόμενο αρχείο από το ίδιο πρόγραμμα αντιστοιχίζεται με τον ίδιο τρόπο.',
        'Τα ζώα συνδέονται με τον ιδιοκτήτη τους από το ονοματεπώνυμό του (ή τον κωδικό του), τα είδη και οι ράτσες από το όνομα. Όταν δύο ζώα έχουν το ίδιο όνομα, ένα αρχείο ραντεβού ή επισκέψεων χρειάζεται και στήλη με το ονοματεπώνυμο του ιδιοκτήτη.',
        'Η ίδια εισαγωγή δεύτερη φορά δεν προσθέτει τίποτα: μια γραμμή με κωδικό ενημερώνει εκείνη την εγγραφή, και μια χωρίς κωδικό ενημερώνει το ίδιο ζώο (ίδιο όνομα και ιδιοκτήτης) ή τον ίδιο ιδιοκτήτη (ίδιο όνομα και τηλέφωνο, ΑΦΜ ή email). Ένας κωδικός που το VetPal χρησιμοποιεί ήδη για άλλον απορρίπτεται, ώστε να μη χαθεί τίποτα.',
        'Οι γραμμές με πρόβλημα (μη έγκυρο ΑΦΜ, άγνωστος ιδιοκτήτης…) παραλείπονται και εμφανίζονται· οι υπόλοιπες εισάγονται. Διορθώστε τις και εισαγάγετε ξανά το αρχείο.',
        'Οι ημερομηνίες γράφονται ως ΕΕΕΕ-ΜΜ-ΗΗ (2026-10-21, με ώρα 2026-10-21 10:30), όπως στα αρχεία παραδειγμάτων· ημερομηνίες όπως 21/10/2026 από άλλα προγράμματα αναγνωρίζονται κι αυτές.',
        'Ένα αρχείο επισκέψεων μπορεί να φέρει και το βάρος: μια στήλη με τίτλο Βάρος, Κιλά ή kg αντιστοιχίζεται μόνη της στο Βάρος (kg).',
      ],
      shots: [
        { name: 'import', caption: 'Εισαγωγή: αφήστε αρχεία ή έναν φάκελο, ή κατεβάστε ένα πρότυπο.' },
        { name: 'import-matching', caption: 'Δύο αρχεία έτοιμα για εισαγωγή, με ανοιχτή την αντιστοίχιση του πρώτου.' },
      ],
    },
    {
      id: 'account', title: 'Ο λογαριασμός σας: πλάνο, χώρος και SMS',
      intro: 'Το όνομά σας πάνω δεξιά ανοίγει το Προφίλ: τα στοιχεία σας, τον κωδικό, τη γλώσσα με την οποία ανοίγει το VetPal, και τι έχει ο λογαριασμός σας.',
      steps: [
        'Τα στοιχεία σας: το όνομά σας ή του ιατρείου. Το email με το οποίο συνδέεστε δεν αλλάζει από εδώ — γράψτε μας και το αλλάζουμε εμείς.',
        'Κωδικός: ο τρέχων και μετά ο νέος δύο φορές. Τουλάχιστον 10 χαρακτήρες με κεφαλαία, πεζά και αριθμό, και όχι κωδικός που έχει εμφανιστεί σε γνωστή διαρροή. Η αλλαγή σας αποσυνδέει από κάθε άλλη συσκευή.',
        'Γλώσσα: η γλώσσα με την οποία ανοίγει το VetPal σε όποια συσκευή συνδεθείτε.',
        'Χώρος: πόσο καταλαμβάνουν τα αρχεία σας από όσο έχετε. Σύρετε τον Χώρο για τα αρχεία σας για να πάρετε περισσότερο, σε πακέτα 50 GB — το πλάνο, ο επιπλέον χώρος και η μηνιαία χρέωση ακολουθούν τον δείκτη, ώστε το κόστος να φαίνεται πριν την αποθήκευση, και ρωτάμε μία φορά ακόμα.',
        'SMS: πόσα σας μένουν για αποστολή και τα πακέτα που μπορείτε να παραγγείλετε (100, 500 ή 1000). Δεν περιλαμβάνονται στο πλάνο και όσα δεν στείλετε δεν λήγουν ποτέ.',
        'Τι πληρώνετε: πόσο βγάζει η τρέχουσα περίοδος αν δεν αλλάξει κάτι. Το Δείτε κάθε περίοδο → τις ανοίγει όλες, με το πλάνο, τον χώρο και τα SMS της καθεμιάς.',
      ],
      tips: [
        'Η περίοδος χρέωσης ξεκινά την ημέρα που μπαίνετε σε ένα πλάνο και διαρκεί έναν μήνα — όχι ημερολογιακό μήνα. Το πλάνο χρεώνεται ολόκληρο, ο χώρος για όσο τον έχετε, και τα SMS στην περίοδο που τα παραγγέλνετε.',
        'Οι τιμές είναι χωρίς ΦΠΑ και δεν χρεώνεται κάτι αυτόματα: επικοινωνούμε πρώτα μαζί σας.',
        'Ο χώρος που έχετε πάρει και τα SMS που έχετε παραγγείλει δεν επιστρέφονται από εδώ — γράψτε μας και τα αφαιρούμε εμείς.',
        'Όταν ο χώρος γεμίσει δεν ανεβαίνουν άλλα αρχεία· ο πίνακας ελέγχου σας προειδοποιεί πριν από αυτό, με σύνδεσμο για να ζητήσετε περισσότερο.',
      ],
      shots: [
        { name: 'account', caption: 'Ο χώρος, με τη μηνιαία χρέωση να ακολουθεί τον δείκτη.' },
        { name: 'bills', caption: 'Τι πληρώνετε: κάθε περίοδος χρέωσης.' },
      ],
    },
    {
      id: 'tips', title: 'Καλό να ξέρετε',
      intro: 'Μερικά πράγματα που λειτουργούν παντού με τον ίδιο τρόπο.',
      steps: [
        'Η Αποθήκευση σας επιστρέφει εκεί που ήσασταν· η Ακύρωση φεύγει χωρίς αποθήκευση.',
        'Ό,τι μόλις έκανε το VetPal εμφανίζεται σε μια μπάρα κάτω από το μενού, με το είδος της εγγραφής («Το ραντεβού A001 δημιουργήθηκε.»): πράσινη όταν έγινε, κόκκινη όταν απορρίφθηκε. Φεύγει μόνη της, ή αμέσως με το × της.',
        'Πριν από κάθε διαγραφή το VetPal ρωτά, αναφέροντας την εγγραφή και τι διαγράφεται μαζί της (ένας ιδιοκτήτης μαζί με τα ζώα του, ένα ζώο με τα ραντεβού και τα αρχεία του…).',
        'Ένα είδος ή μια ράτσα καταχωρίστηκε δύο φορές («Σκύλος» και «Σκυλί»); Ανοίξτε αυτή που θα φύγει και στη Συγχώνευση διαλέξτε την άλλη: οι ασθενείς της (και οι ράτσες ενός είδους) μεταφέρονται εκεί και μετά διαγράφεται.',
        'Λίστες: κλικ στον τίτλο στήλης για ταξινόμηση, το πεδίο αναζήτησης για φιλτράρισμα· οι σύνδεσμοι στη στήλη Σχετικά ανοίγουν ραντεβού, επισκέψεις κ.λπ. της εγγραφής.',
        'Όταν υπάρχει νέα έκδοση του VetPal, εμφανίζεται μια μπάρα επάνω και φορτώνεται στην επόμενη αλλαγή σελίδας.',
        'Όσο γίνονται εργασίες στο VetPal βλέπετε μια σελίδα συντήρησης αντί για τις εγγραφές σας· δεν χάνεται τίποτα και επανέρχεται μόνο του.',
        'Οι ημερομηνίες σε λίστες, πίνακα ελέγχου, βιβλίο και αρχεία εισαγωγής εμφανίζονται ως ΕΕΕΕ-ΜΜ-ΗΗ (2026-10-21). Στα πεδία ημερομηνίας διαλέξτε την ημέρα στο μικρό ημερολόγιο ή πληκτρολογήστε την (2026-10-21 ή 21/10/2026).',
      ],
      shots: [],
    },
  ],

  es: [
    {
      id: 'start', title: 'Primeros pasos',
      intro: 'VetPal se abre en el panel. Todo lo demás está en el menú superior; en un móvil o pantalla pequeña se pliega en el botón ☰.',
      steps: [
        'Calendario: las citas de la semana, por veterinario.',
        'Propietarios, Pacientes, Veterinarios, Citas y Recordatorios: las listas de la clínica. Haga clic en el nombre o el código de un registro (o en el lápiz) para abrir su ficha, en el nombre de un registro vinculado (el propietario de un paciente) para abrir ese, y en + Nuevo para añadir uno.',
        'Especies y Razas: las listas de referencia de los pacientes.',
        'Materiales: stock, lotes y el libro de medicamentos controlados.',
        'Importar: traiga clientes, mascotas y más desde otro programa o desde Excel.',
        'pet.gov.gr ↗ (arriba a la derecha): el acceso para veterinarios del Registro Nacional de Animales de Compañía de Grecia, en una pestaña nueva.',
        'Cómo se usa: esta guía. La bandera arriba a la derecha cambia el idioma (inglés, español, italiano, griego).',
        'Ayuda y comentarios: escríbanos sobre un problema, una idea o una pregunta; la respuesta aparece en la misma página.',
      ],
      tips: [
        'Las visitas (historial clínico) y la medicación se abren desde su paciente, por eso no están en el menú.',
        'Cada cuenta es una clínica propia: ninguna otra cuenta ve ni cambia sus registros o archivos. Una nueva se crea con Cree una cuenta en la página de acceso, y empieza vacía salvo las especies y razas habituales.',
        'Su nombre arriba a la derecha abre su Perfil: cambie su nombre, su email (con su contraseña actual), su contraseña —lo que cierra la sesión en todos los demás dispositivos— y el idioma en que se abre VetPal dondequiera que inicie sesión.',
      ],
      shots: [{ name: 'dashboard', caption: 'El panel: número de registros, notificaciones, stock y próximas citas.' }],
    },
    {
      id: 'dashboard', title: 'El panel',
      intro: 'Un resumen de lo que requiere atención hoy.',
      steps: [
        'Avisar a los propietarios: dos botones que escriben a cada propietario pendiente y no avisado todavía — vea Avisar a los propietarios más abajo.',
        'Notificaciones: recordatorios de los próximos 7 días (vacunas, desparasitaciones, revisiones). Rojo es hoy, ámbar en 2 días; 2/5 es su lugar en la serie. La columna Veterinario muestra el veterinario del recordatorio.',
        'Todos los veterinarios, junto a la fecha: elija un doctor y las notificaciones, las próximas citas y los dos botones Avisar a los propietarios muestran solo lo suyo — sus citas y los recordatorios que lo nombran. Todos los veterinarios devuelve toda la clínica. Los recuentos, el stock y el espacio son de la clínica y no cambian con ello.',
        'Stock bajo: materiales en su stock mínimo o por debajo. Haga clic en uno para actualizarlo.',
        'Lotes que caducan: lotes con existencias que caducan en 60 días; los ya caducados están en rojo.',
        'Próximas citas: las siguientes programadas. Elija otra fecha arriba a la derecha para ver lo que había entonces.',
      ],
      shots: [{ name: 'dashboard-stock', caption: 'Avisos de stock: qué pedir y qué lotes usar primero o desechar.' }],
    },
    {
      id: 'calendar', title: 'Citas y calendario',
      intro: 'Reserve, mueva y cambie la duración de las citas en el calendario semanal.',
      steps: [
        'Abra Calendario. Con ‹ Hoy › o la casilla de fecha cambia de semana, y con la lista de veterinarios ve solo a uno.',
        'Haga clic en un hueco libre para reservar a esa hora, o use + Nueva cita.',
        'En el formulario elija el paciente (escriba parte de su nombre o del propietario), el veterinario, las horas y el motivo, y pulse Guardar.',
        'Arrastre una cita programada para moverla; arrastre su borde inferior para alargarla o acortarla.',
        'Haga clic en una cita para editarla o cambiar su estado (Completada, Cancelada, No se presentó).',
        'En la ficha de una cita guardada, Abrir en el calendario abre la semana a la que pertenece — útil cuando ha llegado desde un paciente o una lista.',
      ],
      tips: ['Solo se pueden eliminar citas programadas que aún no han empezado; las demás se conservan como registro de la clínica.'],
      shots: [
        { name: 'calendar', caption: 'El calendario semanal.' },
        { name: 'appointment-new', caption: 'Una cita nueva: solo se ofrecen horas válidas.' },
      ],
    },
    {
      id: 'patients', title: 'Propietarios y pacientes',
      intro: 'Cada paciente pertenece a un propietario. La ficha del paciente reúne todo lo relativo al animal.',
      steps: [
        'Abra Propietarios o Pacientes y use Buscar… — los pacientes también se encuentran por el nombre del propietario.',
        'Pulse + Nuevo para añadir. Para una mascota nueva de un propietario existente, abra el propietario y use + Añadir en Pacientes.',
        'Abra un paciente para ver su ficha: datos y foto arriba, luego medicación actual, archivos, citas, visitas, recordatorios y medicación.',
        'La ficha se divide en partes, cada una con su título y todas plegadas al principio: Datos (los campos del registro), Salud, Datos del registro, Archivos, Citas, Historial clínico, Recordatorios y Medicación. Pulse un título para abrir esa parte, y otra vez para plegarla; indica cuántos registros —o datos rellenados— tiene, y la próxima vez la ficha se abre como la dejó. En un registro nuevo, Datos ya está abierto.',
        'Cada lista de la ficha tiene + Añadir, que rellena el paciente por usted.',
        'En la lista, Color muestra el color de cada animal y Esterilizado la fecha de la esterilización, – si no lo está.',
        'Para lo que pide el Registro Nacional de Animales de Compañía, vea pet.gov.gr más abajo.',
      ],
      shots: [
        { name: 'patients', caption: 'La lista de pacientes.' },
        { name: 'patient', caption: 'La ficha de un paciente.' },
        { name: 'patient-related', caption: 'Más abajo: las citas y visitas del paciente.' },
      ],
    },
    {
      id: 'pet-gov', title: 'El Registro Nacional de Animales de Compañía (pet.gov.gr)',
      intro: 'VetPal guarda todo lo que el registro griego anota sobre un animal y su propietario, listo para copiar. El registro no permite conectar otros programas, así que nada se envía solo: usted copia y pega.',
      steps: [
        'En la ficha del paciente rellene los datos del registro: el color y el microchip arriba, con los datos del animal, en Salud la última vacuna antirrábica, una enfermedad grave, las enfermedades hereditarias y la fecha de fallecimiento, y en Datos del registro el número de pasaporte, el microchip de la madre, mutilado, rasgos particulares y condición especial. Los campos aparecen solo cuando proceden: la fecha de esterilización si Esterilizado es Sí, la fecha y el código de la muestra para ΕΦΑΓΥΖΣ si es No; la última prueba si hay una enfermedad grave y el título de anticuerpos para la leishmaniosis; el número de autorización para un animal de cría.',
        'En la ficha del propietario: NIF, móvil y teléfono fijo; en Dirección la dirección (calle y número), el municipio y el código postal.',
        'Abra el paciente y despliegue Para pet.gov.gr (debajo de la medicación actual). Muestra todo en el orden del registro; lo que falta se marca, con un enlace para añadirlo.',
        'Pulse pet.gov.gr ↗ (en el menú o en el resumen) e inicie sesión con TAXISnet. Busque por el NIF del propietario o el microchip, o registre un animal nuevo.',
        'Copie cada dato con el botón de al lado, o todo con Copiar todo. Escriba primero el NIF del propietario: nombre, nombre del padre y documento vienen del registro fiscal.',
      ],
      tips: [
        'Las fechas no pueden ser futuras ni anteriores al nacimiento, ni el nacimiento posterior a ellas: el calendario muestra en gris los días no permitidos.',
        'El registro no tiene enlaces a un animal concreto ni forma de traer sus datos a VetPal: los pacientes de una clínica entran con Importar, desde su programa anterior.',
      ],
      shots: [],
    },
    {
      id: 'visits', title: 'Visitas y materiales usados',
      intro: 'Una visita (historial clínico) registra el motivo, el diagnóstico y el tratamiento, y los materiales usados, que actualizan el stock.',
      steps: [
        'En la ficha del paciente, en Historial clínico, pulse + Añadir (desde la página de una cita, la visita queda enlazada también a ella).',
        'Rellene la fecha, el peso en kg si pesó al animal, el motivo, el diagnóstico, el tratamiento y las notas.',
        'En Materiales usados pulse + Añadir material: elija el material, su lote (solo se ofrecen los de ese material) y la cantidad.',
        'Pulse Guardar. La visita y sus materiales se guardan juntos: si una fila se rechaza (por ejemplo un lote caducado), no se guarda nada y se muestra el problema.',
      ],
      tips: ['El número de lote queda en la visita: útil para el pasaporte de la mascota y las retiradas.', 'Si quita una fila de material y guarda, vuelve al stock.'],
      shots: [
        { name: 'visit', caption: 'Una visita.' },
        { name: 'visit-materials', caption: 'Materiales usados en la visita, con sus lotes.' },
      ],
    },
    {
      id: 'weight', title: 'Peso y gráfico de peso',
      intro: 'Cada visita puede registrar el peso del animal; la ficha del paciente lo muestra en un gráfico a lo largo del tiempo.',
      steps: [
        'En el formulario de la visita escriba el peso en Peso (kg), con hasta dos decimales: 12.5 y 12,5 valen y se guardan como 12.50. Déjelo vacío si no se pesó al animal.',
        'El campo solo admite números: las letras y otros caracteres se ignoran al escribir.',
        'En la ficha del paciente, en el título Historial clínico, pulse Gráfico de peso. El gráfico se abre sobre la página: un punto por pesaje, las fechas a escala, los valores escritos en los puntos.',
        'Pulse el botón de descarga arriba a la derecha para guardarlo como imagen PNG (lo bastante nítida para imprimir o enviar por email). Esc o un clic fuera lo cierra.',
      ],
      tips: [
        'Las visitas sin peso no entran en el gráfico; Gráfico de peso está desactivado hasta que al menos una visita tenga peso.',
        'El eje del peso empieza cerca de los pesos del animal, no en cero, para que se vea un cambio de unos cientos de gramos. Con muchos pesajes solo se escriben el primero, el último, el menor y el mayor; todos los valores están en la lista del Historial clínico debajo.',
      ],
      shots: [],
    },
    {
      id: 'medications', title: 'Medicación en casa',
      intro: 'Lo que el animal toma en casa: medicamento, dosis, frecuencia, vía y hasta cuándo. No cambia el stock.',
      steps: [
        'En la ficha del paciente, en Medicación actual, pulse + Añadir (o + Añadir en Medicación más abajo, o en la página de una visita).',
        'Rellene el medicamento, la dosis (p. ej. 0,5 ml), la frecuencia (p. ej. dos veces al día), la vía, el inicio y, si termina, hasta cuándo. Vacío significa que continúa.',
        'Pulse Guardar. Medicación actual muestra lo que toma hoy; el historial completo queda en la lista Medicación.',
      ],
      shots: [
        { name: 'patient-files', caption: 'La medicación actual al principio de la ficha, y luego los archivos.' },
        { name: 'medication-new', caption: 'Una medicación nueva.' },
      ],
    },
    {
      id: 'files', title: 'Archivos e imágenes DICOM',
      intro: 'Análisis, cartas, fotos e imágenes se guardan con el paciente (y opcionalmente con una visita).',
      steps: [
        'En Archivos elija el tipo y, si quiere, la fecha del documento, y suelte los archivos en el recuadro o haga clic para elegirlos (PDF, JPEG, PNG, WebP, DICOM).',
        'Las fotos se abren en un visor con botón de descarga; los PDF en una pestaña nueva.',
        'Imágenes DICOM del equipo de rayos X o ecografía: suelte los archivos .dcm, o pulse Elegir una carpeta DICOM y elija la carpeta exportada; los demás archivos se omiten.',
        'Un estudio aparece como una fila con la etiqueta DICOM. Haga clic en el título para abrirlo en el visor.',
        'En el visor: Contraste (arrastre arriba/abajo para el brillo, izquierda/derecha para el contraste), Mover, Medir (arrastre entre dos puntos; en mm cuando la imagen indica su tamaño), + / − o la rueda para el zoom, Ajustar a la pantalla, Invertir, Restablecer. Los números a la izquierda cambian de imagen, ← → de fotograma, Esc cierra.',
      ],
      tips: ['Las imágenes en JPEG 2000 o JPEG-LS aún no se pueden mostrar: el visor lo indica y ofrece descargar el archivo.'],
      shots: [{ name: 'viewer', caption: 'El visor DICOM con una medición (imagen de ejemplo).' }],
    },
    {
      id: 'reminders', title: 'Recordatorios',
      intro: 'Los recordatorios llevan al panel, a tiempo, vacunas, desparasitaciones y revisiones.',
      steps: [
        'Abra Recordatorios y pulse + Nuevo (o + Añadir en la ficha del paciente).',
        'Elija el paciente, un título y la primera fecha; también un veterinario, si el recordatorio es suyo.',
        'Para repetirlo indique cada cuánto (días, meses y/o años) y, si quiere, el número de veces o una fecha final.',
        'Pulse Guardar. Cada fecha aparece en el panel desde 7 días antes.',
      ],
      shots: [
        { name: 'reminders', caption: 'Los recordatorios.' },
        { name: 'reminder-new', caption: 'Un recordatorio nuevo que se repite cada año.' },
      ],
    },
    {
      id: 'notify', title: 'Avisar a los propietarios',
      intro: 'VetPal avisa al propietario del animal de una cita o un recordatorio por SMS o por correo: de uno en uno, o a todos los del día a la vez.',
      steps: [
        'En el panel cada recordatorio y cada cita próxima llevan dos botones pequeños, SMS y correo. Pulse uno y ese propietario queda avisado solo de eso. En el calendario los mismos dos botones están en la tarjeta de la cita.',
        'Una vez avisado, el botón pasa a ser un ✓ — la hora está en la ayuda — con Reenviar al lado, para que el mismo mensaje no se envíe otra vez sin querer.',
        'Un modo que nunca puede llegar al propietario no tiene botón: sin móvil griego o chipriota no hay botón de SMS, sin correo no hay botón de correo. El botón que solo detiene el reloj — el día ya pasó — queda apagado y lo dice.',
        'Avisar a los propietarios, arriba en el panel, escribe a todos a la vez: un mensaje por propietario no avisado todavía — las citas del día que ve y los recordatorios de los próximos 5 días. Cada botón dice cuántos mensajes son antes de pulsarlo, y pregunta una vez más.',
        'Marque Escribir del otro modo… y a los propietarios a los que ese canal no llega se les escribe del otro; los números de los dos botones cambian con la casilla.',
        'Al anular o borrar una cita, VetPal ofrece avisar al propietario de que se anula — Por SMS, Por correo o ambos. Las casillas empiezan vacías y solo se ofrecen los modos que aún llegan a ese propietario.',
      ],
      tips: [
        'Solo se pregunta por el propietario que ya fue avisado de la cita: no tiene sentido decirle que se anula si nunca supo que existía.',
        'No sale nada sobre algo ya pasado: una cita en cuanto llega su hora, un recordatorio después de su día.',
        'Los SMS van a móviles griegos y chipriotas (69… y ocho dígitos más, o 9… y siete, con o sin 30 / 357). Guarde el móvil en Teléfono y el fijo en Teléfono fijo: a un fijo no se le puede enviar un SMS.',
        'Cada SMS se resta de los que ha pedido (Perfil → SMS) y el mensaje dice cuántos quedan; el correo no cuesta nada. Si se acaban a mitad, el resto se queda sin enviar y VetPal lo dice.',
        'Todavía no sale ningún mensaje de verdad: VetPal lo cuenta y marca la fila con la hora. Cuando el servicio esté conectado, los mismos botones lo enviarán.',
      ],
      shots: [
        { name: 'notify', caption: 'Avisar a los propietarios, y los ✓ en las filas ya avisadas.' },
        { name: 'notify-off', caption: 'Anular una cita: avisar al propietario de que se anula.' },
      ],
    },
    {
      id: 'materials', title: 'Materiales, stock y lotes',
      intro: 'Vacunas, medicamentos, consumibles y alimentos, con su stock y sus lotes.',
      steps: [
        'Abra Materiales ▾ → Materiales y pulse + Nuevo: nombre, categoría, unidad (dosis, ml…), stock y stock mínimo. El panel avisa cuando el stock baja al mínimo (0: nunca).',
        'Cuando llega un pedido, abra Materiales ▾ → Lotes → + Nuevo: material, número de lote, fecha de caducidad, fecha de recepción y cantidad recibida. El stock sube solo.',
        'El stock baja cuando el material se usa en una visita, y vuelve si ese uso se quita.',
        'Tras un recuento, corrija En stock directamente en el material.',
      ],
      tips: ['Eliminar un lote (por ejemplo uno caducado y desechado) resta del stock lo que quedaba de él.'],
      shots: [
        { name: 'menu-materials', caption: 'El menú Materiales.', wide: true },
        { name: 'materials', caption: 'Los materiales con su stock y mínimo.' },
        { name: 'batches', caption: 'Los lotes por fecha de caducidad.' },
      ],
    },
    {
      id: 'register', title: 'Libro de medicamentos controlados',
      intro: 'Cada medicamento controlado recibido y usado, con lote, paciente y propietario: VetPal lo lleva a partir de los lotes y las visitas.',
      steps: [
        'Asigne a materiales como la ketamina o el butorfanol la categoría Medicamento controlado.',
        'Abra Materiales ▾ → Libro de medicamentos controlados. Muestra el mes actual; cambie las fechas arriba.',
        'Los lotes recibidos aparecen con +, los usos en visitas con −; debajo, el stock actual de cada uno.',
        'Pulse Imprimir para una copia en papel (sin el menú).',
      ],
      shots: [{ name: 'register', caption: 'El libro de medicamentos controlados.' }],
    },
    {
      id: 'import', title: 'Importar desde otro programa',
      intro: 'Para pasar a VetPal desde otro programa o traer listas que lleva en Excel: importe archivos CSV o Excel, uno o varios a la vez.',
      steps: [
        'En su programa anterior exporte los clientes, sus mascotas y, si quiere, citas, visitas y medicación en CSV o Excel.',
        'Abra Importar y suelte los archivos en el recuadro, o haga clic para elegirlos. Elegir una carpeta toma toda una carpeta de exportación; los archivos que no son CSV ni Excel se omiten. También vale un zip: se leen los archivos CSV y Excel que contiene.',
        'Para cada archivo VetPal sugiere la lista que rellena (Propietarios, Pacientes…) y qué campo es cada columna. Pulse Correspondencia para revisarla o cambiarla: elija un campo, u Omitir para las columnas que no necesita. Los campos con * son obligatorios.',
        'Pulse Importar. Los archivos se importan en orden — los propietarios antes que sus mascotas, las mascotas antes que sus visitas — y para cada uno ve cuántas filas se añadieron, actualizaron o quedaron sin cambios, y qué líneas no se importaron y por qué.',
        '¿Empieza desde cero? En Plantillas descargue un archivo Excel vacío para la lista que necesita, rellénelo e impórtelo: sus columnas se asignan solas. En Ejemplos los mismos archivos traen unos pocos registros inventados, para ver cómo se rellenan.',
        'Para sacar todos los datos de VetPal — como copia de seguridad, para abrirlos en Excel o para pasarlos a otro VetPal — pulse Exportar todo (.zip) al final de Importar. El zip trae un archivo Excel por lista (propietarios, pacientes, veterinarios, citas, visitas, medicación), numerados en el orden de importación; suelte el zip en Importar y sus archivos se importan solos, con los mismos códigos.',
      ],
      tips: [
        'Recordar esta correspondencia como… la guarda: el próximo archivo del mismo programa se asigna igual.',
        'Las mascotas se enlazan con su propietario por su nombre (o código), las especies y razas por nombre. Cuando dos animales se llaman igual, un archivo de citas o visitas necesita también una columna con el nombre del propietario.',
        'Importar de nuevo el mismo archivo no añade nada: una fila con código actualiza ese registro, y una sin código actualiza la misma mascota (mismo nombre y propietario) o el mismo propietario (mismo nombre y teléfono, NIF o email). Un código que VetPal ya usa para otro se rechaza, así no se sobrescribe nada.',
        'Las líneas con problemas (un NIF no válido, un propietario desconocido…) se dejan fuera y se listan; el resto se importa. Corríjalas e importe de nuevo el archivo.',
        'Las fechas se escriben como AAAA-MM-DD (2026-10-21, con hora 2026-10-21 10:30), como en los archivos de ejemplo; también se entienden fechas como 21/10/2026 de otros programas.',
        'Un archivo de visitas puede traer también el peso: una columna llamada Peso, Weight o kg se asigna sola a Peso (kg).',
      ],
      shots: [
        { name: 'import', caption: 'Importar: suelte archivos o una carpeta, o descargue una plantilla.' },
        { name: 'import-matching', caption: 'Dos archivos listos para importar, con la correspondencia del primero abierta.' },
      ],
    },
    {
      id: 'account', title: 'Su cuenta: plan, espacio y SMS',
      intro: 'Su nombre arriba a la derecha abre el Perfil: sus datos, su contraseña, el idioma con el que abre VetPal y lo que tiene su cuenta.',
      steps: [
        'Sus datos: su nombre o el de la clínica. El correo con el que entra no se cambia aquí — escríbanos y lo cambiamos nosotros.',
        'Contraseña: la actual y luego la nueva dos veces. Al menos 10 caracteres con mayúsculas, minúsculas y un número, y nunca una contraseña aparecida en una filtración conocida. Cambiarla le desconecta de cualquier otro dispositivo.',
        'Idioma: el idioma con el que VetPal abre en cualquier dispositivo en el que entre.',
        'Espacio: cuánto ocupan sus archivos de lo que tiene. Arrastre Espacio para sus archivos para asumir más, en bloques de 50 GB — el plan, el espacio adicional y la tarifa mensual siguen al deslizador, así el coste se ve antes de guardar, y se le pregunta una vez más.',
        'SMS: cuántos le quedan por enviar y los paquetes que puede pedir (100, 500 o 1000). No forman parte del plan y los que no envíe no caducan nunca.',
        'Lo que paga: a cuánto sale el periodo en curso si nada cambia. Ver todos los periodos → los abre todos, cada uno con su plan, su espacio y sus SMS.',
      ],
      tips: [
        'Un periodo de facturación empieza el día en que se entra en un plan y dura un mes, no un mes natural. El plan se cobra entero, el espacio por el tiempo que lo tiene, y los SMS en el periodo en que los pide.',
        'Los precios son sin IVA y no se cobra nada automáticamente: le contactamos primero.',
        'El espacio que ha asumido y los SMS que ha pedido no se devuelven desde aquí — escríbanos y los retiramos.',
        'Cuando el espacio se llena no se pueden subir más archivos; el panel avisa antes, con un enlace para pedir más.',
      ],
      shots: [
        { name: 'account', caption: 'El espacio, con la tarifa mensual siguiendo al deslizador.' },
        { name: 'bills', caption: 'Lo que paga: cada periodo de facturación.' },
      ],
    },
    {
      id: 'tips', title: 'Conviene saber',
      intro: 'Algunas cosas funcionan igual en todas partes.',
      steps: [
        'Guardar le devuelve a donde estaba; Cancelar sale sin guardar.',
        'Lo que VetPal acaba de hacer aparece en una barra bajo el menú, nombrando el registro («Cita A001 creada.»): verde cuando se hizo, roja cuando se rechazó. Desaparece sola, o al momento con su botón ×.',
        'Antes de eliminar algo, VetPal pregunta, nombrando el registro y lo que se elimina con él (un propietario con sus mascotas, una mascota con sus citas y archivos…).',
        '¿Una especie o raza registrada dos veces («Perro» y «Perrito»)? Abra la que sobra y en Fusionar elija la otra: sus pacientes (y las razas de una especie) pasan allí y después se elimina.',
        'Listas: haga clic en el título de una columna para ordenar y use la búsqueda para filtrar; los enlaces de la columna Relacionados abren las citas, visitas, etc. del registro.',
        'Cuando hay una versión nueva de VetPal aparece una barra arriba y se carga en el siguiente cambio de página.',
        'Mientras se trabaja en VetPal verá una página de mantenimiento en lugar de sus registros; no se pierde nada y vuelve por sí solo.',
        'Las fechas en listas, panel, libro y archivos de importación se muestran como AAAA-MM-DD (2026-10-21). En los campos de fecha elija el día en el pequeño calendario o escríbalo (2026-10-21 o 21/10/2026).',
      ],
      shots: [],
    },
  ],

  it: [
    {
      id: 'start', title: 'Primi passi',
      intro: 'VetPal si apre sul pannello. Tutto il resto è nel menu in alto; su un telefono o uno schermo piccolo si raccoglie nel pulsante ☰.',
      steps: [
        'Calendario: gli appuntamenti della settimana, per veterinario.',
        'Proprietari, Pazienti, Veterinari, Appuntamenti e Promemoria: gli elenchi della clinica. Faccia clic sul nome o sul codice di un record (o sulla matita) per aprire la sua scheda, sul nome di un record collegato (il proprietario di un paziente) per aprire quello, e su + Nuovo per aggiungerne uno.',
        'Specie e Razze: gli elenchi di riferimento per i pazienti.',
        'Materiali: scorte, lotti e il registro dei farmaci controllati.',
        'Importa: porti clienti, animali e altro da un altro programma o da Excel.',
        'pet.gov.gr ↗ (in alto a destra): l\'accesso per veterinari del Registro Nazionale degli Animali da Compagnia greco, in una nuova scheda.',
        'Guida: questa guida. La bandiera in alto a destra cambia la lingua (inglese, spagnolo, italiano, greco).',
        'Aiuto e suggerimenti: ci scriva per un problema, un’idea o una domanda; la risposta compare nella stessa pagina.',
      ],
      tips: [
        'Le visite (cartella clinica) e le terapie si aprono dal loro paziente, per questo non sono nel menu.',
        'Ogni account è una clinica a sé: nessun altro account ne vede o ne cambia i record o i file. Uno nuovo si crea con Crei un account nella pagina di accesso, e parte vuoto tranne le specie e razze abituali.',
        'Il suo nome in alto a destra apre il Profilo: cambi il nome, l\'email (con la password attuale), la password — che la disconnette da tutti gli altri dispositivi — e la lingua in cui si apre VetPal ovunque acceda.',
      ],
      shots: [{ name: 'dashboard', caption: 'Il pannello: numero di record, notifiche, scorte e prossimi appuntamenti.' }],
    },
    {
      id: 'dashboard', title: 'Il pannello',
      intro: 'Un riepilogo di ciò che richiede attenzione oggi.',
      steps: [
        'Avvisa i proprietari: due pulsanti che scrivono a ogni proprietario in scadenza non ancora avvisato — veda Avvisare i proprietari più sotto.',
        'Notifiche: promemoria dei prossimi 7 giorni (vaccini, sverminazioni, controlli). Rosso è oggi, ambra entro 2 giorni; 2/5 è la sua posizione nella serie. La colonna Veterinario mostra il veterinario del promemoria.',
        'Tutti i veterinari, accanto alla data: scelga un dottore e le notifiche, i prossimi appuntamenti e i due pulsanti Avvisa i proprietari mostrano solo i suoi — i suoi appuntamenti e i promemoria che lo nominano. Tutti i veterinari riporta l\'intera clinica. I conteggi, le scorte e lo spazio sono della clinica e non cambiano con questo.',
        'Scorte basse: materiali alla scorta minima o sotto. Faccia clic su uno per aggiornarlo.',
        'Lotti in scadenza: lotti con giacenza che scadono entro 60 giorni; quelli già scaduti sono in rosso.',
        'Prossimi appuntamenti: i successivi in programma. Scelga un\'altra data in alto a destra per vedere cosa c\'era allora.',
      ],
      shots: [{ name: 'dashboard-stock', caption: 'Avvisi sulle scorte: cosa ordinare e quali lotti usare prima o eliminare.' }],
    },
    {
      id: 'calendar', title: 'Appuntamenti e calendario',
      intro: 'Prenoti, sposti e cambi la durata degli appuntamenti nel calendario settimanale.',
      steps: [
        'Apra Calendario. Con ‹ Oggi › o il campo data cambia settimana, e con l\'elenco dei veterinari ne vede uno solo.',
        'Faccia clic su uno spazio libero per prenotare a quell\'ora, o usi + Nuovo appuntamento.',
        'Nel modulo scelga il paziente (scriva parte del suo nome o del proprietario), il veterinario, gli orari e il motivo, poi Salva.',
        'Trascini un appuntamento in programma per spostarlo; trascini il bordo inferiore per allungarlo o accorciarlo.',
        'Faccia clic su un appuntamento per modificarlo o cambiarne lo stato (Completato, Annullato, Non presentato).',
        'Nella scheda di un appuntamento salvato, Apri nel calendario apre la settimana a cui appartiene — utile quando ci è arrivato da un paziente o da un elenco.',
      ],
      tips: ['Si possono eliminare solo appuntamenti in programma non ancora iniziati; gli altri restano come registro della clinica.'],
      shots: [
        { name: 'calendar', caption: 'Il calendario settimanale.' },
        { name: 'appointment-new', caption: 'Un nuovo appuntamento: sono proposti solo orari validi.' },
      ],
    },
    {
      id: 'patients', title: 'Proprietari e pazienti',
      intro: 'Ogni paziente appartiene a un proprietario. La scheda del paziente riunisce tutto ciò che riguarda l\'animale.',
      steps: [
        'Apra Proprietari o Pazienti e usi Cerca… — i pazienti si trovano anche col nome del proprietario.',
        'Prema + Nuovo per aggiungere. Per un nuovo animale di un proprietario esistente, apra il proprietario e usi + Aggiungi in Pazienti.',
        'Apra un paziente per la sua scheda: dati e foto in alto, poi terapie in corso, file, appuntamenti, visite, promemoria e terapie.',
        'La scheda è divisa in parti, ognuna con il suo titolo e tutte chiuse all\'inizio: Dati (i campi del record), Salute, Dati del registro, File, Appuntamenti, Cartella clinica, Promemoria e Terapie. Prema un titolo per aprire quella parte, e di nuovo per chiuderla; indica quanti record — o dati compilati — contiene, e la volta successiva la scheda si apre come l\'ha lasciata. In un record nuovo, Dati è già aperto.',
        'Ogni elenco della scheda ha + Aggiungi, che compila il paziente per lei.',
        'Nell\'elenco, Colore mostra il colore di ogni animale e Sterilizzato la data della sterilizzazione, – se non lo è.',
        'Per ciò che chiede il Registro Nazionale degli Animali da Compagnia, veda pet.gov.gr più sotto.',
      ],
      shots: [
        { name: 'patients', caption: 'L\'elenco dei pazienti.' },
        { name: 'patient', caption: 'La scheda di un paziente.' },
        { name: 'patient-related', caption: 'Più in basso: appuntamenti e visite del paziente.' },
      ],
    },
    {
      id: 'pet-gov', title: 'Il Registro Nazionale degli Animali da Compagnia (pet.gov.gr)',
      intro: 'VetPal conserva tutto ciò che il registro greco annota su un animale e il suo proprietario, pronto da copiare. Il registro non permette di collegare altri programmi, quindi nulla viene inviato da solo: lei copia e incolla.',
      steps: [
        'Nella scheda del paziente compili i dati del registro: colore e microchip in alto, con i dati dell\'animale, in Salute l\'ultima vaccinazione antirabbica, una malattia grave, le malattie ereditarie e la data di morte, e in Dati del registro il numero di passaporto, il microchip della madre, mutilato, segni particolari e qualifica speciale. I campi compaiono solo quando servono: la data di sterilizzazione se Sterilizzato è Sì, data e codice del campione per ΕΦΑΓΥΖΣ se è No; l\'ultimo test se c\'è una malattia grave e il titolo anticorpale per la leishmaniosi; il numero di autorizzazione per un animale da riproduzione.',
        'Nella scheda del proprietario: partita IVA, cellulare e telefono fisso; in Indirizzo l\'indirizzo (via e numero civico), il comune e il CAP.',
        'Apra il paziente e apra Per pet.gov.gr (sotto le terapie in corso). Mostra tutto nell\'ordine del registro; ciò che manca è segnalato, con un link per aggiungerlo.',
        'Prema pet.gov.gr ↗ (nel menu o nel riepilogo) e acceda con TAXISnet. Cerchi per partita IVA del proprietario o microchip, o registri un nuovo animale.',
        'Copi ogni dato con il pulsante accanto, o tutto con Copia tutto. Inserisca prima la partita IVA del proprietario: nome, paternità e documento arrivano dal registro fiscale.',
      ],
      tips: [
        'Le date non possono essere future né precedenti alla nascita, né la nascita successiva a esse: il calendario mostra in grigio i giorni non consentiti.',
        'Il registro non ha link a un singolo animale né un modo per portare i suoi dati in VetPal: i pazienti di una clinica entrano con Importa, dal programma precedente.',
      ],
      shots: [],
    },
    {
      id: 'visits', title: 'Visite e materiali usati',
      intro: 'Una visita (cartella clinica) registra motivo, diagnosi e trattamento, e i materiali usati, che aggiornano le scorte.',
      steps: [
        'Nella scheda del paziente, in Cartella clinica, prema + Aggiungi (dalla pagina di un appuntamento la visita viene collegata anche ad esso).',
        'Compili data, il peso in kg se ha pesato l\'animale, motivo, diagnosi, trattamento e note.',
        'In Materiali usati prema + Aggiungi materiale: scelga il materiale, il lotto (sono proposti solo quelli di quel materiale) e la quantità.',
        'Prema Salva. Visita e materiali si salvano insieme: se una riga viene rifiutata (per esempio un lotto scaduto), non si salva nulla e il problema viene mostrato.',
      ],
      tips: ['Il numero di lotto resta nella visita: utile per il passaporto dell\'animale e i richiami.', 'Se toglie una riga di materiale e salva, la quantità torna in magazzino.'],
      shots: [
        { name: 'visit', caption: 'Una visita.' },
        { name: 'visit-materials', caption: 'I materiali usati nella visita, con i lotti.' },
      ],
    },
    {
      id: 'weight', title: 'Peso e grafico del peso',
      intro: 'Ogni visita può registrare il peso dell\'animale; la scheda del paziente lo mostra in un grafico nel tempo.',
      steps: [
        'Nel modulo della visita scriva il peso in Peso (kg), con al massimo due decimali: 12.5 e 12,5 vanno bene e si salvano come 12.50. Lo lasci vuoto se l\'animale non è stato pesato.',
        'Il campo accetta solo numeri: lettere e altri caratteri vengono ignorati mentre scrive.',
        'Nella scheda del paziente, nel titolo Cartella clinica, prema Grafico del peso. Il grafico si apre sopra la pagina: un punto per ogni pesata, le date in scala, i valori scritti sui punti.',
        'Prema il pulsante di download in alto a destra per salvarlo come immagine PNG (abbastanza nitida per stamparla o inviarla per email). Esc o un clic fuori lo chiude.',
      ],
      tips: [
        'Le visite senza peso non entrano nel grafico; Grafico del peso è disattivato finché almeno una visita non ha un peso.',
        'L\'asse del peso parte vicino ai pesi dell\'animale, non da zero, così si vede anche una variazione di qualche centinaio di grammi. Con molte pesate sono scritti solo il primo, l\'ultimo, il minimo e il massimo; tutti i valori sono nell\'elenco della Cartella clinica sotto.',
      ],
      shots: [],
    },
    {
      id: 'medications', title: 'Terapie a casa',
      intro: 'Ciò che l\'animale prende a casa: farmaco, dose, frequenza, via e fino a quando. Non cambia le scorte.',
      steps: [
        'Nella scheda del paziente, in Terapie in corso, prema + Aggiungi (o + Aggiungi in Terapie più in basso, o nella pagina di una visita).',
        'Compili farmaco, dose (es. 0,5 ml), frequenza (es. due volte al giorno), via, inizio e, se finisce, fino a quando. Vuoto significa in corso.',
        'Prema Salva. Terapie in corso mostra cosa prende oggi; lo storico completo resta nell\'elenco Terapie.',
      ],
      shots: [
        { name: 'patient-files', caption: 'Le terapie in corso all\'inizio della scheda, poi i file.' },
        { name: 'medication-new', caption: 'Una nuova terapia.' },
      ],
    },
    {
      id: 'files', title: 'File e immagini DICOM',
      intro: 'Esami, lettere, foto e immagini diagnostiche si conservano con il paziente (e facoltativamente con una visita).',
      steps: [
        'In File scelga il tipo e, se vuole, la data del documento, poi trascini i file nel riquadro o faccia clic per sceglierli (PDF, JPEG, PNG, WebP, DICOM).',
        'Le foto si aprono in un visualizzatore con il pulsante di download; i PDF in una nuova scheda.',
        'Immagini DICOM dall\'apparecchio radiologico o ecografico: trascini i file .dcm, o prema Scegli una cartella DICOM e scelga la cartella esportata; gli altri file vengono saltati.',
        'Uno studio appare come una riga con l\'etichetta DICOM. Faccia clic sul titolo per aprirlo nel visualizzatore.',
        'Nel visualizzatore: Contrasto (trascini su/giù per la luminosità, sinistra/destra per il contrasto), Sposta, Misura (trascini tra due punti; in mm quando l\'immagine ne indica la dimensione), + / − o la rotellina per lo zoom, Adatta allo schermo, Inverti, Ripristina. I numeri a sinistra cambiano immagine, ← → fotogramma, Esc chiude.',
      ],
      tips: ['Le immagini in JPEG 2000 o JPEG-LS non si possono ancora mostrare: il visualizzatore lo indica e propone di scaricare il file.'],
      shots: [{ name: 'viewer', caption: 'Il visualizzatore DICOM con una misura (immagine di esempio).' }],
    },
    {
      id: 'reminders', title: 'Promemoria',
      intro: 'I promemoria portano per tempo sul pannello vaccini, sverminazioni e controlli.',
      steps: [
        'Apra Promemoria e prema + Nuovo (o + Aggiungi nella scheda del paziente).',
        'Scelga il paziente, un titolo e la prima data; anche un veterinario, se il promemoria è suo.',
        'Per ripeterlo indichi ogni quanto (giorni, mesi e/o anni) e, se vuole, il numero di volte o una data finale.',
        'Prema Salva. Ogni data compare sul pannello da 7 giorni prima.',
      ],
      shots: [
        { name: 'reminders', caption: 'I promemoria.' },
        { name: 'reminder-new', caption: 'Un nuovo promemoria che si ripete ogni anno.' },
      ],
    },
    {
      id: 'notify', title: 'Avvisare i proprietari',
      intro: 'VetPal avvisa il proprietario dell\'animale di un appuntamento o di un promemoria via SMS o via email: uno per volta, o tutti quelli del giorno in una volta.',
      steps: [
        'Nel pannello ogni promemoria e ogni appuntamento in arrivo hanno due piccoli pulsanti, SMS ed email. Ne prema uno e quel proprietario viene avvisato solo di quello. Nel calendario gli stessi due pulsanti stanno sulla scheda dell\'appuntamento.',
        'Una volta avvisato, il pulsante diventa un ✓ — l\'ora è nel suggerimento — con Rinvia accanto, così lo stesso messaggio non parte una seconda volta per sbaglio.',
        'Un modo che non può mai raggiungere il proprietario non ha alcun pulsante: senza cellulare greco o cipriota non c\'è il pulsante SMS, senza email non c\'è quello email. Il pulsante fermato solo dall\'orologio — il giorno è passato — è spento e lo dice.',
        'Avvisa i proprietari, in cima al pannello, scrive a tutti in una volta: un messaggio per ogni proprietario non ancora avvisato — gli appuntamenti del giorno mostrato e i promemoria dei 5 giorni successivi. Ogni pulsante dice quanti messaggi sono prima di premerlo, e chiede ancora una volta.',
        'Spunti Scrivi nell\'altro modo… e ai proprietari che quel canale non raggiunge si scrive nell\'altro; i numeri sui due pulsanti cambiano con la casella.',
        'Annullando o eliminando un appuntamento, VetPal propone di avvisare il proprietario che è annullato — Via SMS, Via email o entrambi. Le caselle partono vuote e vengono offerti solo i modi che raggiungono ancora quel proprietario.',
      ],
      tips: [
        'Si chiede solo per il proprietario già avvisato dell\'appuntamento: non ha senso dirgli che è annullato se non ha mai saputo che c\'era.',
        'Non parte nulla per qualcosa già passato: un appuntamento quando arriva la sua ora, un promemoria dopo il suo giorno.',
        'Gli SMS vanno a cellulari greci e ciprioti (69… e altre otto cifre, o 9… e altre sette, con o senza 30 / 357). Tenga il cellulare in Telefono e il fisso in Telefono fisso: a un fisso non si può inviare un SMS.',
        'Ogni SMS viene scalato da quelli ordinati (Profilo → SMS) e il messaggio dice quanti restano; l\'email non costa nulla. Se finiscono a metà, il resto non viene inviato e VetPal lo dice.',
        'Per ora nessun messaggio parte davvero: VetPal lo conta e segna la riga con l\'ora. Quando il servizio sarà collegato, gli stessi pulsanti lo invieranno.',
      ],
      shots: [
        { name: 'notify', caption: 'Avvisa i proprietari, e i ✓ sulle righe già avvisate.' },
        { name: 'notify-off', caption: 'Annullare un appuntamento: avvisare il proprietario.' },
      ],
    },
    {
      id: 'materials', title: 'Materiali, scorte e lotti',
      intro: 'Vaccini, farmaci, materiali di consumo e alimenti, con scorte e lotti.',
      steps: [
        'Apra Materiali ▾ → Materiali e prema + Nuovo: nome, categoria, unità (dosi, ml…), scorta e scorta minima. Il pannello avvisa quando la scorta scende al minimo (0: mai).',
        'Quando arriva una consegna, apra Materiali ▾ → Lotti → + Nuovo: materiale, numero di lotto, data di scadenza, data di ricevimento e quantità ricevuta. La scorta sale da sola.',
        'La scorta scende quando il materiale si usa in una visita, e torna se quell\'uso viene tolto.',
        'Dopo un inventario, corregga In magazzino direttamente nel materiale.',
      ],
      tips: ['Eliminare un lotto (per esempio uno scaduto e buttato) toglie dalle scorte ciò che ne restava.'],
      shots: [
        { name: 'menu-materials', caption: 'Il menu Materiali.', wide: true },
        { name: 'materials', caption: 'I materiali con scorta e minimo.' },
        { name: 'batches', caption: 'I lotti per data di scadenza.' },
      ],
    },
    {
      id: 'register', title: 'Registro dei farmaci controllati',
      intro: 'Ogni farmaco controllato ricevuto e usato, con lotto, paziente e proprietario: VetPal lo tiene a partire da lotti e visite.',
      steps: [
        'Assegni a materiali come ketamina o butorfanolo la categoria Farmaco controllato.',
        'Apra Materiali ▾ → Registro dei farmaci controllati. Mostra il mese in corso; cambi le date in alto.',
        'I lotti ricevuti compaiono con +, gli usi nelle visite con −; sotto, la scorta attuale di ciascuno.',
        'Prema Stampa per una copia su carta (senza il menu).',
      ],
      shots: [{ name: 'register', caption: 'Il registro dei farmaci controllati.' }],
    },
    {
      id: 'import', title: 'Importare da un altro programma',
      intro: 'Per passare a VetPal da un altro programma o portare elenchi tenuti in Excel: importi file CSV o Excel, uno o più alla volta.',
      steps: [
        'Dal programma precedente esporti i clienti, i loro animali e, se vuole, appuntamenti, visite e terapie in CSV o Excel.',
        'Apra Importa e trascini i file nel riquadro, o faccia clic per sceglierli. Scegli una cartella prende un\'intera cartella di esportazione; i file che non sono CSV o Excel vengono saltati. Va bene anche uno zip: vengono letti i file CSV ed Excel che contiene.',
        'Per ogni file VetPal suggerisce l\'elenco che riempie (Proprietari, Pazienti…) e quale campo è ogni colonna. Prema Corrispondenza per controllarla o cambiarla: scelga un campo, o Salta per le colonne che non servono. I campi con * sono obbligatori.',
        'Prema Importa. I file vengono importati in ordine — i proprietari prima dei loro animali, gli animali prima delle visite — e per ciascuno vede quante righe sono state aggiunte, aggiornate o lasciate invariate, e quali righe non sono state importate e perché.',
        'Parte da zero? In Modelli scarichi un file Excel vuoto per l\'elenco che le serve, lo compili e lo importi: le colonne si associano da sole. In Esempi gli stessi file contengono alcuni record inventati, per vedere come si compilano.',
        'Per portare fuori tutti i dati da VetPal — come copia di sicurezza, per aprirli in Excel o per passarli a un altro VetPal — prema Esporta tutto (.zip) in fondo a Importa. Lo zip contiene un file Excel per ogni elenco (proprietari, pazienti, veterinari, appuntamenti, visite, terapie), numerati nell\'ordine di importazione; trascini lo zip in Importa e i suoi file si importano da soli, con gli stessi codici.',
      ],
      tips: [
        'Ricorda questa corrispondenza come… la conserva: il prossimo file dello stesso programma viene associato allo stesso modo.',
        'Gli animali sono collegati al proprietario tramite il suo nome (o codice), specie e razze tramite il nome. Quando due animali hanno lo stesso nome, un file di appuntamenti o visite richiede anche una colonna con il nome del proprietario.',
        'Importare di nuovo lo stesso file non aggiunge nulla: una riga con codice aggiorna quel record, una senza codice aggiorna lo stesso animale (stesso nome e proprietario) o lo stesso proprietario (stesso nome e telefono, partita IVA o email). Un codice che VetPal usa già per un altro viene rifiutato, così nulla viene sovrascritto.',
        'Le righe con problemi (una partita IVA non valida, un proprietario sconosciuto…) vengono escluse ed elencate; le altre vengono importate. Le corregga e importi di nuovo il file.',
        'Le date si scrivono come AAAA-MM-GG (2026-10-21, con ora 2026-10-21 10:30), come nei file di esempio; si capiscono anche date come 21/10/2026 da altri programmi.',
        'Un file di visite può portare anche il peso: una colonna chiamata Peso, Weight o kg viene associata da sola a Peso (kg).',
      ],
      shots: [
        { name: 'import', caption: 'Importa: trascini file o una cartella, o scarichi un modello.' },
        { name: 'import-matching', caption: 'Due file pronti da importare, con la corrispondenza del primo aperta.' },
      ],
    },
    {
      id: 'account', title: 'Il suo account: piano, spazio e SMS',
      intro: 'Il suo nome in alto a destra apre il Profilo: i suoi dati, la password, la lingua con cui VetPal si apre e quello che il suo account ha.',
      steps: [
        'I suoi dati: il suo nome o quello della clinica. L\'email con cui accede non si cambia qui — ci scriva e la cambiamo noi.',
        'Password: quella attuale e poi la nuova due volte. Almeno 10 caratteri con maiuscole, minuscole e un numero, e mai una password comparsa in una violazione nota. Cambiarla la disconnette da ogni altro dispositivo.',
        'Lingua: la lingua con cui VetPal si apre su qualsiasi dispositivo da cui accede.',
        'Spazio: quanto occupano i suoi file di quello che ha. Trascini Spazio per i suoi file per prenderne di più, a blocchi di 50 GB — il piano, lo spazio aggiuntivo e la tariffa mensile seguono il cursore, così il costo si vede prima di salvare, e le viene chiesto ancora una volta.',
        'SMS: quanti le restano da inviare e i pacchetti che può ordinare (100, 500 o 1000). Non fanno parte del piano e quelli che non invia non scadono mai.',
        'Quanto paga: a quanto arriva il periodo in corso se non cambia nulla. Vedi ogni periodo → li apre tutti, ognuno con il suo piano, il suo spazio e i suoi SMS.',
      ],
      tips: [
        'Un periodo di fatturazione inizia il giorno in cui si entra in un piano e dura un mese, non un mese di calendario. Il piano si paga intero, lo spazio per il tempo in cui lo tiene, e gli SMS nel periodo in cui li ordina.',
        'I prezzi sono IVA esclusa e non viene addebitato nulla automaticamente: la contattiamo prima.',
        'Lo spazio che ha preso e gli SMS che ha ordinato non si restituiscono da qui — ci scriva e li togliamo noi.',
        'Quando lo spazio è pieno non si caricano altri file; il pannello avvisa prima, con un link per chiederne di più.',
      ],
      shots: [
        { name: 'account', caption: 'Lo spazio, con la tariffa mensile che segue il cursore.' },
        { name: 'bills', caption: 'Quanto paga: ogni periodo di fatturazione.' },
      ],
    },
    {
      id: 'tips', title: 'Buono a sapersi',
      intro: 'Alcune cose funzionano allo stesso modo ovunque.',
      steps: [
        'Salva la riporta dove si trovava; Annulla esce senza salvare.',
        'Quello che VetPal ha appena fatto compare in una barra sotto il menu, con il tipo di record («Appuntamento A001 creato.»): verde quando è stato fatto, rossa quando è stato rifiutato. Va via da sola, o subito con il suo pulsante ×.',
        'Prima di eliminare qualcosa VetPal chiede conferma, indicando il record e cosa viene eliminato con esso (un proprietario con i suoi animali, un animale con appuntamenti e file…).',
        'Una specie o una razza inserita due volte («Cane» e «Cagnolino»)? Apra quella da togliere e in Unisci scelga l\'altra: i suoi pazienti (e le razze di una specie) passano lì, poi viene eliminata.',
        'Elenchi: faccia clic sul titolo di una colonna per ordinare e usi la ricerca per filtrare; i link nella colonna Collegati aprono appuntamenti, visite ecc. del record.',
        'Quando c\'è una nuova versione di VetPal compare una barra in alto e si carica al cambio di pagina successivo.',
        'Mentre si lavora su VetPal vedrà una pagina di manutenzione invece dei suoi record; non si perde nulla e torna da sé.',
        'Le date in elenchi, pannello, registro e file di importazione sono mostrate come AAAA-MM-GG (2026-10-21). Nei campi data scelga il giorno sul piccolo calendario o lo scriva (2026-10-21 o 21/10/2026).',
      ],
      shots: [],
    },
  ],
};
