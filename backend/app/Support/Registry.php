<?php

namespace App\Support;

use App\Services\AppointmentService;
use App\Services\ChargeService;
use App\Services\ClinicUserService;
use App\Services\HospitalizationService;
use App\Services\LedgerService;
use App\Services\MedicationService;
use App\Services\NotificationService;
use App\Services\PrescriptionService;
use App\Services\StockService;
use Illuminate\Support\Facades\Lang;
use LogicException;

/**
 * Metadata for every clinic table. It drives the generic API (validation,
 * search, sort, filters) and is sent to the Angular app, which
 * builds its lists and forms from it. Tables are in dependency order
 * (parents first), which is also the order the legacy copy uses.
 *
 * Table keys: pk (ID column), prefix (new IDs are prefix + number: O001),
 * display (column naming a record), detail (tells namesakes apart),
 * detail_always (true: that detail on every option of a dropdown, not only on the
 * namesakes' — an owner's phone is what the clinic picks them by, and one showing
 * on some rows and not others reads as missing data rather than as a tie broken),
 * contact (shown where the record is referenced), lookup (reference list),
 * option_with (a linked record whose name follows in dropdowns: a patient's owner —
 * and the one the import narrows a name lookup by), option_names (the same for the
 * dropdown alone, where a name lookup by it would make no sense: an appointment's pet),
 * related (which children a **list row** links to in its «Related» column, with a count:
 * every one of them by default, `false` for none, or a list naming exactly those worth
 * the jump — Registry::relatedChildren(), and no counts are read for the rest, one
 * COUNT … GROUP BY per child per page being the price of each.
 *
 * The rule the answers follow: the column belongs on a list of **things** — an owner, a
 * species, a breed, a room, a material, a lot — where «how many, and show me» is the
 * question the list is read with; it does not belong on a list of **events** — an
 * appointment, a visit, a prescription, a medication, an entry of the books — where the
 * row is one thing that happened and everything hanging off it is on its own card, a
 * click away through the row's own name. A link also goes where the records are really
 * read rather than to their list (a room's and a vet's appointments open the calendar:
 * READ_AT in frontend/src/app/shared/record-table.ts).
 *
 * This is the **list's** question, not the card's: a card still holds every child it has,
 * which is what a card is for (edit-page's own `hiddenChildren` is where one is left off
 * because the card shows it better),
 * deletable (only records with this status and a 'future' time still ahead can be
 * deleted; 'message' explains it),
 * keep_first (['message' => …]: the record a 'default_first' field falls back to — the
 * table's first, App\Services\RecordService::firstId — is never deleted, by the delete
 * itself or by a merge away from it; renaming it is an ordinary edit, and every record
 * after it is deleted as usual. It also keeps the list from running out, which is what an
 * appointment's required room needs),
 * held_by (['table', 'fk', 'where', 'message']: a row of this table is not deleted —
 * by itself or with a parent it cascades from — while a row of that table links to it
 * by 'fk' and holds the 'where' values: an animal still in hospital. 'message' names
 * the record by :name; a 409),
 * warner (a class with rowWarnings(array $row): string[] — what is worth saying about a
 * row that has been saved, without ever refusing it: a room booked twice over. Asked of
 * the written row, so it has its own id, and only about a save that really happened),
 * display_en (the column a row is named by **to a reader reading English**, where the
 * row has one: species and breeds ship with both names (database/data/reference_data.php,
 * where the English ones were there so that a CSV written in English could be matched on
 * import) and a clinic reading the app in English was shown «Σκύλος» all the same. It
 * names a row only where the row is named **on another record** — a list's linked
 * column, a dropdown, a card's subtitle, a document, the owners' portal — and falls back
 * to the stored name for a row that has no English one, a species the clinic added
 * itself having none. The table's **own** list and card go on showing what is stored,
 * because that is what the clinic typed and what a save writes back. Registry::nameSql),
 * describer (a class with descriptions(?array $ids): array — [id => what the record is
 * called], asked on every **read** of a table whose display column the app writes
 * itself: the books' entries name a visit, an appointment or a delivery, and the word
 * for it has to be the reader's own language and not the one the row happened to be
 * written in. The stored column stays what a search and a sort work on, and what a
 * record whose own links have since been tidied up is left saying),
 * occupant (['by' => a class with occupants(array $ids): array, 'label' => the column's
 * title]: what is in each of these records **now**, [id => the names of what is in it],
 * asked on every read of the **list** and drawn in a column of its own beside the name.
 * The cages' is the ward's own service: «is it free?» is the question that list is read
 * with, and nothing stored on a cage can answer it — a cage is not changed by an animal
 * being put in it. The class stays on the server, as a describer's does; the browser is
 * handed the label alone),
 * order ([column, direction]: how a list is sorted when the URL asks for nothing.
 * A list draws no code column, so what it is ordered by has to be something the
 * reader can see — owners and materials by name, visits and money newest first.
 * Without it a list falls back to the pk, as every list used to),
 * computed (list columns the browser works out from the row instead of reading
 * off it: ['repeat' => ['label' =>, 'kind' =>, 'after' =>, 'from' => [...]]] — the
 * reminders' three intervals said as one «every 3 months». 'kind' names the
 * function in frontend/src/app/shared/record-table.ts, 'after' the field the
 * column follows and 'from' the fields it is made of. Nothing sorts by one,
 * there being no column to sort, and a form never draws one),
 * insertable (false: nobody in the clinic creates a row — it is written from
 * elsewhere, an owner's portal order — so RecordService::create refuses and the
 * list draws no «New» button; the rows are still read and edited as any other),
 * menu (false: not in the main menu), group (the menu group:
 * 'clinic' for the clinic itself — its vets and its rooms, 'stock' for materials,
 * 'accounting' for the books; a grouped table is in no other part of the menu),
 * moves_stock (saving or deleting one changes stock: the stored row is passed on
 * to App\Listeners\AdjustStock),
 * ledger (saving or deleting one changes the books — a batch's cost, a charge, a payment:
 * the stored row is passed on to App\Listeners\AdjustLedger, which is the only way an
 * entry's amount, paid_amount and status are kept),
 * validity (saving or deleting one works a prescription's `valid_until` out again — the
 * prescription itself, or one of the medicines on it: the stored row is passed on to
 * App\Listeners\StampValidity, so a medicine moved from one prescription to another is
 * worked out on both. The date is the law's and not the clinic's, so it is written this
 * way and not by the card's endpoint: a row the generic API or an import wrote is dated
 * all the same),
 * notify (the owner can be told about these rows: 'about' is what
 * App\Repositories\NotifyRepository calls them, 'due' is the field holding the time
 * they are told of (the very one that map names), 'off' is the field and value that
 * mean one has been called off — a cancelled appointment — and 'retell' are the
 * fields whose change makes "the owner was told" untrue, so the stamps saying so
 * are dropped when one of them is saved differently: App\Listeners\ForgetNotified),
 *
 * Field keys:
 *   type        text | textarea | email | date | datetime | enum | fk
 *   required    must have a value
 *   ref         fk: the referenced table
 *   options     enum: code => English label (translated in the UI)
 *   label       column title, if not derived from the column name
 *   alias       input key holding a name to look up instead of the ID (species "Dog")
 *   depends     fk: must belong to the record chosen in this other field (breed → species)
 *   show        smallest screen size the list column is shown on (md | lg | xl)
 *   show_parent fk: show this column of the chosen record under the field (a patient's owner)
 *   show_contact fk: show the chosen record itself under the field — a link to it and
 *               its own 'contact' columns (a patient's owner, to open or ring)
 *   label_with_parent  fk: in lists, the linked record's 'option_with' name follows its own
 *               ("Λούνα — Μαρία Παπαδοπούλου"), and the search box finds it by that name too
 *   hours, step datetime: the times the form offers ([from, to] hours, minutes between choices)
 *   after       datetime: must be later than this other field (an appointment's end after its start)
 *   min, max, default   integer, decimal: allowed range, and the value when left empty
 *   default_first   fk: left empty, it takes the table's first record (App\Services\
 *               RecordService::firstId) — an appointment's room, every clinic having one,
 *               so a form, a drag and an import need not name it. A stored value is never
 *               replaced, and nothing has to be matched for it on an import.
 *   decimals    decimal: digits after the point (stored and shown with exactly that many)
 *   money       decimal: an amount of money, so lists show it as the language writes euro
 *               («€1.250,00») rather than as the bare number the column holds — the one
 *               formatting the app already has (frontend/src/app/shared/money.ts)
 *   hint        a note shown under the form field (English; translated in the UI)
 *   readonly    true: the clinic reads it and cannot type into it — the card draws the value
 *               instead of a box and App\Services\RecordService::normalize takes it out of
 *               every save, keeping what the row had (a new record takes 'default'). For a
 *               column the app itself keeps: an entry's paid amount and status, which only a
 *               payment moves (App\Services\LedgerService::recount)
 *   list        false: in the form only, not a column of the list (details the list has no room for)
 *   nowrap      true: its list column is never broken across lines, so the column is at
 *               least as wide as the value (a microchip's 15 digits, which have nothing
 *               to break on and read as two numbers when they are wrapped). For a value
 *               that is read as one thing and is short enough to be given its width —
 *               never for free text, which would push every other column off the page.
 *   not_before  date: can't be earlier than this other date field (sterilized after birth). Checked
 *               both ways: the error names the date just changed, and the form's calendars keep
 *               each date on its side of the other.
 *   list_shows  enum: what its list column shows per choice instead of the choice's label — another
 *               field of the row (its value, or the label when that is empty) or a fixed text
 *               ("sterilized": the sterilization date for Yes, "–" for No)
 *   only_if     [field => value or [values]]: only while that other field has (one of) those values
 *               (shown in the form, kept when saved); otherwise it is emptied (a sterilization date
 *               once "sterilized" is No)
 *   section     the form puts it under this folding headline instead of the fields a card
 *               always shows (English; translated in the UI). The sections come in the order
 *               they first appear, each holding every field that names it, wherever it sits
 *               here — so a field keeps its place among the list columns.
 *   past        date: can't be in the future (a sterilization date, a date of death)
 *   confirm     email: nothing is sent to the address until the owner has confirmed it by
 *               following a one-time link (App\Services\OwnerEmailService). The row keeps the
 *               address that was confirmed, so changing the field unconfirms it by itself, and
 *               every row the app hands out carries the answer ('email' → 'email_confirmed')
 *   future      enum: ['when' => a datetime field, 'options' => codes] — the only
 *               options allowed while that time is still ahead
 *
 * Field types also include integer (whole numbers), decimal (a number such as
 * a weight, "12,5" or "12.5" → 12.50), phone (digits only) and vat (a Greek
 * VAT number, ΑΦΜ: 9 digits with a valid check digit).
 * A table's 'validator' is a class with rowErrors(array $data): string[] for
 * rules across fields (a reminder's interval of at most 50 years).
 * A table's 'locker' is a class with lockedFields(string $id): array<field, why>
 * for the fields of a saved row that may not change now (a vet's address while
 * an invitation waits on it [454]); RecordService::normalize refuses a change.
 *   on_delete   fk: 'set null' when deleting the linked record only clears the link; otherwise
 *               deleting it deletes this record too (ON DELETE CASCADE, see the migrations)
 *   keeps_name  fk: the row keeps the **name** of the record the link pointed at, in a column
 *               of its own ('patient_id' → 'patient_name', Registry::keptName), written the
 *               moment that record is deleted (App\Services\RecordService::keepNames) and
 *               shown wherever the link's name would be. What was done and what was charged
 *               outlive the pet, the vet or the material they were about, and say what they
 *               were about — a nulled link alone would leave «Ραντεβού 2026-11-02, —».
 *               Only ever read while the link itself is empty; a save that writes the link,
 *               to a record or to nothing, clears it (App\Support\Tenant::links)
 */
final class Registry
{
    /**
     * What one record of $table is called, in the language of the request
     * («Ασθενής», «Patient»): what a message about saving or deleting one says
     * it was, instead of calling everything a record.
     */
    public static function kind(string $table): string
    {
        return __(self::get($table)['singular']);
    }

    /** Longest record ID (VARCHAR(30) columns), for primary keys and the links to them. */
    public const ID_LENGTH = 30;

    /**
     * Longest name a row keeps of a deleted record ('keeps_name' columns,
     * VARCHAR(300)): room for a pet's name and its owner's together, and the
     * length a kept name is cut to rather than refusing the delete over it.
     */
    public const NAME_LENGTH = 300;

    public const TABLES = [
        'owners' => [
            'subtitle' => ['phone', 'email'],
            'label' => 'Owners', 'singular' => 'Owner',
            // Their animals, which is what an owner is read for. Not the entries
            // of the books against them: what anybody owes is a report of its own
            // (/accounting/debtors), and the owner's card lists them all the same.
            'related' => ['patients'],
            'pk' => 'owner_id', 'prefix' => 'O', 'display' => 'name',
            'detail' => 'phone',              // tells namesakes apart in dropdowns
            'detail_always' => true,          // …and is on every one of them: an owner is
            // chosen by ringing them, so «Μαρία Παπαδοπούλου (6901234567)» is read off the
            // box itself, and the lists keep the plain name (RecordService::labelsOf).
            'contact' => ['phone', 'email'],  // shown where an owner is referenced
            'order' => ['name', 'asc'],
            'fields' => [
                'owner_id' => ['type' => 'text', 'required' => true],
                'name' => ['type' => 'text', 'required' => true],
                // Nothing is emailed to it until the owner has followed the link we send them.
                'email' => ['type' => 'email', 'show' => 'md', 'confirm' => true],
                'phone' => ['type' => 'phone', 'show' => 'lg'],
                // What pet.gov.gr also asks for: a landline beside the mobile, the municipality and postal code.
                'landline' => ['type' => 'phone', 'label' => 'Landline', 'list' => false],
                // The ΑΦΜ and the address are read on the card (and found by the search
                // box, which reads every field): a list looks an owner up by name,
                // rings them or writes to them.
                'vat_number' => ['type' => 'vat', 'label' => 'VAT number', 'list' => false],
                'address' => ['type' => 'text', 'list' => false, 'hint' => 'Street and number', 'section' => 'Address'],
                'municipality' => ['type' => 'text', 'label' => 'Municipality', 'list' => false, 'section' => 'Address'],
                'postal_code' => ['type' => 'text', 'label' => 'Postal code', 'list' => false, 'section' => 'Address'],
                // What the owner has said about being written to. One answer for both
                // channels, and only about appointments and reminders
                // (App\Support\Notifiable): the confirmation link, the clinic's own
                // emails and answers to their portal requests still go.
                // Not 'required': a save that leaves it out (an import, the API) keeps
                // the column's 'yes' rather than being refused, and «—» is that too.
                'notify' => ['type' => 'enum', 'default' => 'yes', 'list' => false,
                    'label' => 'SMS and email notifications', 'hint' => 'Appointment and reminder messages',
                    'section' => 'Preferences', 'options' => ['yes' => 'Yes', 'no' => 'No']],
                // Whether confirming their address invites them to the portal
                // (App\Services\OwnerEmailService::confirm) — or, with the address
                // already confirmed, switching this to «Yes» or the email back to
                // that address does (OwnerEmailService::afterSave). «No» sends no invitation;
                // they can still ask for a link on the portal's own page. And «No»
                // whatever is sent while the owner wants no messages: an invitation is
                // one ('forced' — RecordService::normalize, and the card locks the box).
                'portal_invite' => ['type' => 'enum', 'default' => 'yes', 'list' => false,
                    'forced' => ['by' => 'notify', 'when' => 'no', 'value' => 'no'],
                    'label' => 'Invite to the owners’ portal', 'hint' => 'Sent once the owner confirms their email address',
                    'section' => 'Preferences', 'options' => ['yes' => 'Yes', 'no' => 'No']],
            ],
        ],
        'species' => [
            'label' => 'Species', 'singular' => 'Species',
            'pk' => 'species_id', 'prefix' => 'S', 'display' => 'name', 'display_en' => 'name_en', 'lookup' => true,
            'order' => ['name', 'asc'],
            'fields' => [
                'species_id' => ['type' => 'text', 'required' => true],
                'name' => ['type' => 'text', 'required' => true],
                'name_en' => ['type' => 'text', 'label' => 'Name (English)', 'show' => 'md'],
            ],
        ],
        'breeds' => [
            'label' => 'Breeds', 'singular' => 'Breed',
            'pk' => 'breed_id', 'prefix' => 'B', 'display' => 'name', 'display_en' => 'name_en', 'lookup' => true,
            'order' => ['name', 'asc'],
            'fields' => [
                'breed_id' => ['type' => 'text', 'required' => true],
                'species_id' => ['type' => 'fk', 'ref' => 'species', 'required' => true, 'label' => 'Species', 'alias' => 'species'],
                'name' => ['type' => 'text', 'required' => true],
                'name_en' => ['type' => 'text', 'label' => 'Name (English)', 'show' => 'md'],
            ],
        ],
        'patients' => [
            'label' => 'Patients', 'singular' => 'Patient',
            'pk' => 'patient_id', 'prefix' => 'P', 'display' => 'name', 'detail' => 'date_of_birth',
            // **An animal in hospital is not deleted** ('held_by'): its stay
            // would lose its link and stand open on the board, the calendar and
            // its cage with no card to discharge it from. The clinic discharges
            // it first. Asked of the whole delete, so an owner whose pet is in
            // the ward is refused as well (RecordService::delete).
            'held_by' => ['table' => 'hospitalizations', 'fk' => 'patient_id', 'where' => ['status' => 'in'],
                'message' => ':name is in hospital right now. Discharge it before deleting it.'],
            // The line under the heading on the card: what this animal is, and
            // whose. A list of the record's own fields, said in the reader's
            // language by the browser (core/meta.ts), so a table gets one by
            // being entered here and nothing else has to know.
            // 'age' is not a field: the app works it out from the date of birth
            // (shared/age-text.ts), and it is listed here so it reads where a vet
            // expects it — what the animal is, then how old, then whose.
            'subtitle' => ['species_id', 'breed_id', 'sex', 'age', 'owner_id'],
            // No «Related» column: an animal's appointments, visits, reminders,
            // medications and prescriptions are the five parts of its own card,
            // each with its count in the headline, and the row's name opens that
            // card. Five links and five counted columns per page said the same
            // thing twice and took the width the list needs for the animal.
            'related' => false,
            'option_with' => 'owner_id', // dropdowns: "Λούνα — Μαρία Παπαδοπούλου"
            'order' => ['name', 'asc'],
            'fields' => [
                'patient_id' => ['type' => 'text', 'required' => true],
                // The animal first: the list is read down its own column, and a card is
                // headed by the pet rather than by whose it is.
                'name' => ['type' => 'text', 'required' => true],
                // The owner under the field, as every patient dropdown shows theirs: a
                // link to the owner and their phone and email, to open or to ring.
                'owner_id' => ['type' => 'fk', 'ref' => 'owners', 'required' => true, 'show' => 'md', 'show_contact' => true],
                // «Παπαγάλος» on one line, not «Παπαγά-λος»: a species is one word and
                // short enough to be given the width it needs.
                'species_id' => ['type' => 'fk', 'ref' => 'species', 'required' => true, 'label' => 'Species', 'alias' => 'species', 'nowrap' => true],
                'breed_id' => ['type' => 'fk', 'ref' => 'breeds', 'label' => 'Breed', 'alias' => 'breed', 'depends' => 'species_id', 'list' => false],
                // Everything below sterilized is what the National Companion Animal Registry (pet.gov.gr) records.
                'breed_note' => ['type' => 'text', 'label' => 'Breed details', 'list' => false, 'hint' => 'For a mixed breed: likely breeds or a description'],
                'sex' => ['type' => 'enum', 'options' => ['Male' => 'Male', 'Female' => 'Female', 'Unknown' => 'Unknown'],
                    'show' => 'lg', 'nowrap' => true], // «Αρσενικό» on one line, not «Αρσε-νικό»
                // Spayed / neutered; empty: not recorded.
                // Read on the card, with the date and the sample beside it: a list of
                // patients is there to find the animal, not to report on it.
                'sterilized' => ['type' => 'enum', 'options' => ['yes' => 'Yes', 'no' => 'No'], 'label' => 'Sterilized', 'list' => false],
                // What pet.gov.gr also asks for: the sterilization date, the colour, the pet passport.
                'sterilized_on' => ['type' => 'date', 'label' => 'Sterilization date', 'list' => false, 'only_if' => ['sterilized' => 'yes'],
                    'not_before' => 'date_of_birth', 'past' => true],
                // Not sterilized: the registry wants the sample sent to ΕΦΑΓΥΖΣ instead.
                'sample_sent_on' => ['type' => 'date', 'label' => 'Sample sent on', 'list' => false, 'only_if' => ['sterilized' => 'no'],
                    'not_before' => 'date_of_birth', 'past' => true, 'hint' => 'ΕΦΑΓΥΖΣ sample, for an animal not sterilized'],
                'sample_code' => ['type' => 'text', 'label' => 'Sample code', 'list' => false, 'only_if' => ['sterilized' => 'no']],
                // Not a list column either: the age is read on the card, and in a dropdown
                // it is still what tells two pets of the same name apart ('detail' above).
                'date_of_birth' => ['type' => 'date', 'list' => false, 'past' => true],
                'color' => ['type' => 'text', 'label' => 'Colour', 'list' => false],
                // 15 digits with nothing to break on: the column is given the width of
                // the number rather than wrapping it over two lines ('nowrap').
                'microchip' => ['type' => 'text', 'show' => 'xl', 'nowrap' => true],
                'rabies_vaccinated_on' => ['type' => 'date', 'label' => 'Last rabies vaccination', 'list' => false,
                    'not_before' => 'date_of_birth', 'past' => true, 'section' => 'Health'],
                // A carrier of a serious disease; empty: none.
                'serious_disease' => ['type' => 'enum', 'options' => ['rabies' => 'Rabies', 'leishmaniasis' => 'Leishmaniasis', 'other' => 'Other disease'],
                    'label' => 'Serious disease', 'list' => false, 'hint' => 'Empty: not a carrier', 'section' => 'Health'],
                'serious_disease_other' => ['type' => 'text', 'label' => 'Which disease', 'list' => false, 'only_if' => ['serious_disease' => 'other'],
                    'section' => 'Health'],
                'disease_tested_on' => ['type' => 'date', 'label' => 'Last test', 'list' => false,
                    'only_if' => ['serious_disease' => ['rabies', 'leishmaniasis', 'other']], 'not_before' => 'date_of_birth', 'past' => true,
                    'section' => 'Health'],
                'antibody_titer' => ['type' => 'text', 'label' => 'Antibody titre', 'list' => false, 'only_if' => ['serious_disease' => 'leishmaniasis'],
                    'section' => 'Health'],
                'hereditary_conditions' => ['type' => 'text', 'label' => 'Hereditary conditions', 'list' => false,
                    'hint' => 'That make breeding dangerous; empty: none', 'section' => 'Health'],
                'died_on' => ['type' => 'date', 'label' => 'Date of death', 'list' => false, 'not_before' => 'date_of_birth', 'past' => true,
                    'section' => 'Health'],
                'passport_number' => ['type' => 'text', 'label' => 'Passport number', 'list' => false, 'section' => 'Registry details'],
                'mother_microchip' => ['type' => 'text', 'label' => 'Mother\'s microchip', 'list' => false, 'section' => 'Registry details'],
                'mutilated' => ['type' => 'enum', 'options' => ['yes' => 'Yes', 'no' => 'No'], 'label' => 'Mutilated', 'list' => false,
                    'section' => 'Registry details'],
                'special_features' => ['type' => 'textarea', 'label' => 'Special features', 'list' => false, 'section' => 'Registry details',
                    'hint' => 'Hereditary or acquired features that identify the animal'],
                'special_role' => ['type' => 'enum', 'options' => ['breeding' => 'Breeding animal', 'assistance' => 'Assistance animal',
                    'working' => 'Working dog', 'therapy' => 'Therapy animal'], 'label' => 'Special status', 'list' => false,
                    'section' => 'Registry details'],
                'breeding_approval' => ['type' => 'text', 'label' => 'Breeding approval number', 'list' => false, 'only_if' => ['special_role' => 'breeding'],
                    'section' => 'Registry details'],
            ],
        ],
        // The clinic itself — who works in it and where (menu group 'clinic', with
        // the rooms below): not animals' records but the practice's own lists.
        'veterinarians' => [
            'label' => 'Vets', 'singular' => 'Vet', 'group' => 'clinic',
            'pk' => 'veterinarian_id', 'prefix' => 'V', 'display' => 'name',
            'order' => ['name', 'asc'],
            // Their appointments, and they open the **calendar** on this vet
            // rather than a list of rows (READ_AT in shared/record-table.ts), the
            // way a room's already do: that is where a day's work is read. Not
            // their reminders or the prescriptions they signed — those are read
            // about the animal, never about the vet.
            'related' => ['appointments'],
            // The address is held while an invitation waits on it or a colleague
            // signs in as the vet [454].
            'locker' => ClinicUserService::class,
            'fields' => [
                'veterinarian_id' => ['type' => 'text', 'required' => true],
                'name' => ['type' => 'text', 'required' => true],
                'specialty' => ['type' => 'text', 'show' => 'md'],
                'email' => ['type' => 'email', 'show' => 'lg'],
                'phone' => ['type' => 'phone', 'show' => 'lg'],
                'license_number' => ['type' => 'text', 'list' => false],
                // A vet added to the list is one who works here [252]: the box opens on it
                // rather than on nothing, which is also what a form with no «—» in a
                // required list has to have.
                'status' => ['type' => 'enum', 'options' => ['active' => 'Active', 'inactive' => 'Inactive'],
                    'required' => true, 'default' => 'active', 'show' => 'md'],
            ],
        ],
        // The clinic's consultation rooms: every appointment is booked into one,
        // and a clinic always has at least one — made with the account
        // (App\Services\ReferenceDataService) and kept ('keep_first'). A reference
        // list of its own, so renaming «Αίθουσα 1» to «Χειρουργείο» is an
        // ordinary edit and nothing else has to know.
        'rooms' => [
            'label' => 'Rooms', 'singular' => 'Room', 'group' => 'clinic',
            'pk' => 'room_id', 'prefix' => 'W', 'display' => 'name', 'lookup' => true,
            'order' => ['name', 'asc'],
            // The first one is never deleted: it is the room an appointment takes
            // when the box is left empty, so a clinic that lost it could book
            // nothing. The rooms added after it are deleted like any other record.
            'keep_first' => ['message' => 'The first room is the one an appointment is put in when no room is chosen, so it can\'t be deleted. Rename it instead, or delete one of the others.'],
            'fields' => [
                'room_id' => ['type' => 'text', 'required' => true],
                'name' => ['type' => 'text', 'required' => true],
                // The one free-text column a list keeps: without it the rooms are a list of names.
                'notes' => ['type' => 'textarea', 'show' => 'xl'],
            ],
        ],
        // Where a hospitalized animal is kept: the clinic's cages, boxes,
        // incubators, oxygen cage and isolation (menu group 'clinic', beside the
        // vets and the consultation rooms). A reference list of its own, so
        // renaming «Κλουβί 3» is an ordinary edit — and unlike the rooms there
        // is no first one to keep: a stay's cage is optional, so a practice that
        // never names its cages loses nothing by having none, and none is seeded.
        'cages' => [
            'label' => 'Cages', 'singular' => 'Cage', 'group' => 'clinic',
            'pk' => 'cage_id', 'prefix' => 'D', 'display' => 'name', 'lookup' => true,
            'order' => ['name', 'asc'],
            // «Is it free?» is what a cage list is read with, and a count of every
            // stay it has ever held answers another question (section 4), so there
            // are still no «Related» links here. What is in it **now** is the
            // answer, and the list says it in a column of its own: the open stays
            // naming the cage, by the animal's name, read for the page in one query
            // and stored nowhere.
            'related' => false,
            'occupant' => ['by' => HospitalizationService::class, 'label' => 'In it now'],
            'fields' => [
                'cage_id' => ['type' => 'text', 'required' => true],
                'name' => ['type' => 'text', 'required' => true],
                // «Θερμοκοιτίδα» on one line: one word, read down the column.
                'kind' => ['type' => 'enum', 'required' => true, 'default' => 'cage', 'show' => 'md', 'nowrap' => true,
                    'options' => ['cage' => 'Cage', 'box' => 'Box', 'incubator' => 'Incubator',
                        'oxygen' => 'Oxygen cage', 'isolation' => 'Isolation']],
                // The one free-text column a list keeps, as the rooms' is: without
                // it the cages are a list of names.
                'notes' => ['type' => 'textarea', 'show' => 'xl'],
            ],
        ],
        // The columns sms_sent_at and email_sent_at are not fields: they say when
        // the owner was last told about the appointment, are set by sending
        // (App\Services\NotifyService) and are never typed into a form.
        'appointments' => [
            'label' => 'Appointments', 'singular' => 'Appointment',
            'pk' => 'appointment_id', 'prefix' => 'A', 'display' => 'start_time',
            // Dropdowns: the pet's name and its owner's follow the hour ("2026-11-02
            // 11:00 — Λούνα — Μαρία Παπαδοπούλου"), through the patient's own
            // option_with — an hour on its own says nothing about whose appointment it
            // is, and the box is searched by what is in the label. Not 'option_with':
            // that one also tells the import to find a record by its parent's name,
            // and an appointment is never «the one of Λούνα» (a pet has many).
            'option_names' => 'patient_id',
            'order' => ['start_time', 'desc'],
            // Completed, cancelled and no-show appointments are the clinic's record:
            // kept. A **scheduled** one goes whenever it was [249] — the hour having
            // passed does not make a booking that never happened worth keeping, and
            // a day's leftovers are tidied up the morning after, not before.
            'deletable' => ['status' => 'scheduled', 'message' => 'Only scheduled appointments can be deleted.'],
            // The owner can be told about one — and told that it is off when it is
            // cancelled or deleted (App\Services\NotifyService). Moved to another time
            // or another patient, it is not the thing they were told about any more.
            'notify' => ['about' => 'appointment', 'due' => 'start_time', 'off' => ['status' => 'cancelled'], 'retell' => ['start_time', 'patient_id']],
            // Booking a room that is already taken at that hour is saved and said, not refused.
            'warner' => AppointmentService::class,
            'menu' => false, // the calendar is where appointments are read; the list is still reached from a patient (and the dashboard)
            // And no «Related» column: an appointment is one thing that happened
            // at an hour, and the visit it led to, what was charged and the bill
            // are all on its own card.
            'related' => false,
            'fields' => [
                'appointment_id' => ['type' => 'text', 'required' => true, 'show' => 'md'],
                // The animal it is for. Deleting the pet does not delete the appointment
                // ('set null'): what the clinic did on a day stands, and the pet's name
                // (with its owner's) stays on it, which is all a past appointment needs
                // to be read. So the column is nullable while the field is required, as
                // the room's is.
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'show_parent' => 'owner_id',
                    'on_delete' => 'set null', 'keeps_name' => true],
                // Times offered in the form: clinic hours 08:00–20:00 in 15-minute steps.
                'start_time' => ['type' => 'datetime', 'required' => true, 'hours' => [8, 20], 'step' => 15],
                // Not a list column: the same date over again, and the hour an
                // appointment ends at is read on the calendar or on its card.
                'end_time' => ['type' => 'datetime', 'list' => false, 'hours' => [8, 20], 'step' => 15, 'after' => 'start_time'],
                // Before it starts an appointment can't be completed or a no-show.
                // An appointment being made is an appointment scheduled [252]: the
                // one word a new one can start at, and now its own default, so the
                // box opens on it and a save with no status at all means the same.
                'status' => ['type' => 'enum', 'options' => ['scheduled' => 'Scheduled', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'No-show'],
                    'required' => true, 'default' => 'scheduled',
                    'future' => ['when' => 'start_time', 'options' => ['scheduled', 'cancelled']]],
                'reason' => ['type' => 'text', 'show' => 'lg'],
                // The vet seeing the animal. Optional, and a deleted vet only
                // loses the link ('set null'): the appointment is the clinic's,
                // so it stands — with what has been billed against it — under no
                // vet, rather than the clinic's diary being deleted along with
                // whoever has left it.
                'veterinarian_id' => ['type' => 'fk', 'ref' => 'veterinarians', 'label' => 'Vet', 'on_delete' => 'set null',
                    'keeps_name' => true, 'show' => 'md'],
                // Which consultation room it is booked into. Required — every clinic has
                // at least one room and an empty box takes the first ('default_first') —
                // but the column is nullable all the same: deleting a room leaves its
                // appointments standing ('set null'), and such an appointment asks for a
                // room the next time it is saved. Booking one room twice over is allowed
                // and only warned about (App\Services\AppointmentService), never refused.
                // Not in 'retell': the owner is told a pet, a day and an hour, never a
                // room, so moving one between rooms leaves what they were told true.
                'room_id' => ['type' => 'fk', 'ref' => 'rooms', 'required' => true, 'default_first' => true,
                    'on_delete' => 'set null', 'keeps_name' => true, 'show' => 'xl'],
            ],
        ],
        /*
         * An owner asking for an appointment, from the owners' portal — the one
         * row the portal may create (App\Services\AppointmentRequestService).
         *
         * It carries a **day and a part of the day** and no hour, because an
         * hour is not something VetPal could honestly offer an owner: the hours
         * above are one constant for every practice, and there are no opening
         * days, no holidays, no vet schedules and no stored length to work a
         * free slot out of. So the owner says when would suit and the clinic
         * books the hour — which is also what the thing *is*, a request being
         * the clinic's to accept.
         *
         * `requested_at` and `answered_at` are not fields: they say when the
         * owner asked and when the clinic answered, are written by the service,
         * and are never typed into a form — the stamps' own shape, as
         * appointments.email_sent_at is.
         */
        'appointment_requests' => [
            'label' => 'Appointment Requests', 'singular' => 'Appointment Request',
            // 'X' because 'Q', the obvious letter for a request, is the
            // prescriptions'. A code is drawn in no list and said in no message
            // [161], so the letter is only ever met in the search box.
            'pk' => 'request_id', 'prefix' => 'X', 'display' => 'preferred_date',
            // Soonest first: a work queue is read from the top, unlike the lists
            // of what has happened. Being ordered by a date is also what gives
            // the list its «από … έως …» pickers (Registry::periodColumn).
            'order' => ['preferred_date', 'asc'],
            // **The list is in two** [244]: the asks still waiting above, what
            // has been answered below. A request is the one record somebody
            // outside the clinic writes, so this list is a work queue and a
            // record of what was done with it at the same time, and the two are
            // read differently — the queue soonest first, because it is work to
            // do, and the rest newest first, because it is what happened. The
            // front list is one value of one column; everything else of that
            // column is the list under it, which is why a filter may name
            // several codes (RecordService::listOptions). Drawn by
            // pages/list-page.html, which is the only reader of this key.
            'queue' => ['column' => 'status', 'value' => 'pending', 'rest' => 'Answered'],
            // The pet and its owner follow the date, a bare day naming a request
            // no better than an hour names an appointment.
            'option_names' => 'patient_id',
            // A request is one thing that was asked: the appointment it became is
            // a link on its own card, not a column of children.
            'related' => false,
            'fields' => [
                'request_id' => ['type' => 'text', 'required' => true, 'show' => 'md'],
                // As on an appointment: deleting the pet only clears the link and
                // the row keeps the name, so what was asked for still says what
                // it was about.
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'show_parent' => 'owner_id',
                    'on_delete' => 'set null', 'keeps_name' => true],
                'preferred_date' => ['type' => 'date', 'required' => true, 'label' => 'Preferred day'],
                'second_date' => ['type' => 'date', 'label' => 'Second choice', 'list' => false,
                    'hint' => 'Another day that would suit, if the first one cannot be managed.'],
                'part_of_day' => ['type' => 'enum', 'required' => true, 'default' => 'any', 'label' => 'Part of the day',
                    'options' => ['morning' => 'Morning (08:00–12:00)', 'midday' => 'Midday (12:00–16:00)',
                        'evening' => 'Evening (16:00–20:00)', 'any' => 'Any time'], 'show' => 'md'],
                'urgency' => ['type' => 'enum', 'required' => true, 'default' => 'whenever', 'label' => 'How soon',
                    'options' => ['asap' => 'As soon as possible', 'this_week' => 'This week', 'whenever' => 'No hurry'],
                    'show' => 'md'],
                'reason' => ['type' => 'text', 'show' => 'lg'],
                'status' => ['type' => 'enum', 'required' => true, 'default' => 'pending',
                    'options' => ['pending' => 'Pending', 'booked' => 'Booked', 'declined' => 'Declined',
                        'withdrawn' => 'Withdrawn'], 'show' => 'md'],
                // The booking it became. Written by the accept flow and by nothing
                // else, so the card reads it where the box would be; deleting that
                // appointment only clears it.
                'appointment_id' => ['type' => 'fk', 'ref' => 'appointments', 'label' => 'Booked as', 'list' => false,
                    'readonly' => true, 'on_delete' => 'set null',
                    'hint' => 'The appointment made of this request. Booking one from the dashboard writes it.'],
                // The clinic writing to itself: never shown to the owner.
                'note' => ['type' => 'textarea', 'list' => false, 'label' => 'Note',
                    'hint' => 'For the clinic. The owner never reads it.'],
            ],
        ],
        'clinical_history' => [
            'label' => 'Clinical History', 'singular' => 'Clinical History',
            'menu' => false, // reached from its patient (and the dashboard), not the main menu
            // A visit is an event too: its medicines, the materials it used, what
            // it charged, its bill and the prescriptions written at it are the
            // parts of its card — and the card already leaves three of them out
            // as said better elsewhere (edit-page's `hiddenChildren`), which a
            // column of five links beside every row contradicted.
            'related' => false,
            'pk' => 'record_id', 'prefix' => 'H', 'display' => 'visit_date',
            'order' => ['visit_date', 'desc'],
            // Dropdowns: the pet and its owner follow the date, as an appointment's
            // hour carries them — a bare date names a visit no better than an hour
            // names an appointment (a charge and an entry both pick one).
            'option_names' => 'patient_id',
            'fields' => [
                'record_id' => ['type' => 'text', 'required' => true, 'show' => 'md'],
                // As on an appointment: a deleted pet leaves the visit standing, under its
                // name. A visit is what was done to an animal on a day — the one thing a
                // clinic is least able to lose, and the parent of the charges and the
                // materials used, which stand with it.
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'label_with_parent' => true,
                    'show_parent' => 'owner_id', 'on_delete' => 'set null', 'keeps_name' => true],
                // The pet's appointments only, once a pet is chosen — and choosing an
                // appointment first fills the pet in (App\Services\RecordService::options
                // and shared/combobox.ts, as a breed does with its species). A visit of
                // one pet never belongs to another's appointment, and the server refuses
                // the pair as well.
                'appointment_id' => ['type' => 'fk', 'ref' => 'appointments', 'list' => false, 'on_delete' => 'set null',
                    'keeps_name' => true, 'depends' => 'patient_id'],
                'visit_date' => ['type' => 'date', 'required' => true],
                'weight_kg' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => 9999.99, 'label' => 'Weight (kg)', 'show' => 'lg'],
                'complaint' => ['type' => 'text', 'show' => 'md'],
                'diagnosis' => ['type' => 'text', 'show' => 'lg'],
                // What was done and what the vet wrote to themselves are paragraphs: in a
                // list they make every row as tall as the longest of them, and the
                // complaint with the diagnosis already says what the visit was.
                'treatment' => ['type' => 'textarea', 'list' => false],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        /*
         * An animal kept in the clinic, and the sheet written while it is in.
         *
         * Everything else VetPal keeps happens at a **moment** — a booking, a
         * visit, a prescription, a medication — and none of it could say that an
         * animal is in the building **now**, which is the question a ward is read
         * with every hour of the day: who is in, where, since when, when it goes
         * home.
         *
         * It carries no money and no stock of its own. A stay names the **visit**
         * it belongs to (`record_id`) and the charges, the materials used and the
         * bill are read there, exactly as they always were: one episode, one bill,
         * rather than a second parent for every line of the books and a ward dose
         * the controlled-drugs register could not see.
         *
         * **In the menu** [241], after the owners' waiting asks. It was taken out
         * of it [232] on the reasoning that the place a ward is read whole is the
         * dashboard, and that a menu row which mostly opens an empty list is a
         * row spent on the days nothing is admitted — but a clinic that keeps
         * animals in reads the ward the other way round as well («what did we do
         * with that dog last month»), and the dashboard only ever answers for
         * **now**. The row is back where the Registry's own order has always put
         * it, under the asks and over the clinic's lists: the rail is built from
         * this file, so nothing else had to move.
         */
        'hospitalizations' => [
            'label' => 'Hospitalizations', 'singular' => 'Hospitalization',
            // In the main menu, and reached as well from the dashboard's «In the
            // ward» block, from the calendar's ward week [213], from the animal's
            // own card and from the cage holding it.
            'pk' => 'stay_id', 'prefix' => 'Y', 'display' => 'admitted_at',
            // Newest first — and, being a date, what the list's «από … έως …»
            // narrows by (Registry::periodColumn): a ward is also read by month.
            'order' => ['admitted_at', 'desc'],
            // **A stay is not a moment but a span** [284], so «από … έως …» asks
            // whether it **overlaps** those days and not whether it began in
            // them: it began before the period ended and had not ended before
            // it began. Without this, asking the ward for last week lost exactly
            // the animals that had been in longest — the one admitted in October
            // and still in is the one a reader is most sure to be looking for.
            // An open stay has no end, so a null `discharged_at` passes the far
            // half by itself. Registry::periodEnd, the same test the calendar's
            // ward tab is drawn by (HospitalizationRepository::overlapping).
            'period_end' => 'discharged_at',
            // Dropdowns: the pet and its owner follow the hour, as a visit's date
            // and an appointment's hour carry theirs.
            'option_names' => 'patient_id',
            // An event: the sheet is a folding part of its own card, which the
            // row's own name opens (section 4).
            'related' => false,
            // **The list is in two** [282], as the owners' asks are [244]: the
            // animals in the ward **now** above, the stays that have ended
            // below. A ward is a thing to be looked after and a record of what
            // was looked after, and the question it is opened with is almost
            // always the first of the two — which an animal admitted last March
            // has no business standing between. The halves are one set of
            // records: the same search, the same days and the same arrows
            // narrow both, and a stay discharged on its card is in the lower
            // one on the way back. 'rest' is what that lower half is called,
            // the upper being the status's own word («Νοσηλεύεται»): «Answered»
            // says nothing about a stay, and neither «Discharged» nor any other
            // single code would, three of them being down there.
            //
            // **And the animals still in are themselves in two** ('overdue'): the
            // ones whose «Expected out» day has gone by are a section of their
            // own under the rest of the ward — an owner told «Friday» on a
            // Monday is waiting to hear, and a stay nobody discharged on its card
            // is found there too. Read by the day alone (before today), so an
            // animal expected out today is not overdue until tomorrow.
            'queue' => ['column' => 'status', 'value' => 'in', 'rest' => 'Finished',
                'overdue' => ['column' => 'expected_discharge', 'label' => 'Overdue for discharge']],
            // Under the card's heading: which animal, where it is, how it stands.
            'subtitle' => ['patient_id', 'cage_id', 'status'],
            // An animal is in hospital once, and a stay that has ended needs the
            // hour it ended (the validator). A cage already holding another animal
            // is worth a word and never a refusal — two kittens in one cage is a
            // real thing, exactly as a room booked twice over is (the warner).
            'validator' => HospitalizationService::class,
            'warner' => HospitalizationService::class,
            'fields' => [
                'stay_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                // As on a visit: a deleted pet leaves the stay standing under the
                // name it kept. What the clinic did to an animal is the last thing
                // it may lose.
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'label_with_parent' => true,
                    'show_parent' => 'owner_id', 'on_delete' => 'set null', 'keeps_name' => true],
                // No 'hours': an animal comes in at three in the morning, so the
                // form offers the whole day rather than the clinic's own hours.
                'admitted_at' => ['type' => 'datetime', 'required' => true, 'label' => 'Admitted', 'step' => 15],
                'reason' => ['type' => 'text', 'required' => true, 'show' => 'md',
                    'hint' => 'Why it is in: gastroenteritis, after surgery, observation…'],
                'cage_id' => ['type' => 'fk', 'ref' => 'cages', 'label' => 'Cage', 'show' => 'md',
                    'on_delete' => 'set null', 'keeps_name' => true,
                    'hint' => 'Where it is kept. Empty: the clinic does not name its cages.'],
                'veterinarian_id' => ['type' => 'fk', 'ref' => 'veterinarians', 'label' => 'Vet', 'show' => 'lg',
                    'on_delete' => 'set null', 'keeps_name' => true, 'hint' => 'Who is looking after it.'],
                'expected_discharge' => ['type' => 'date', 'label' => 'Expected out', 'show' => 'lg',
                    'hint' => 'What the owner is told to expect. The discharge itself is below.'],
                'status' => ['type' => 'enum', 'required' => true, 'default' => 'in', 'nowrap' => true,
                    'options' => ['in' => 'In hospital', 'discharged' => 'Discharged', 'died' => 'Died',
                        'referred' => 'Referred on']],
                // The visit the stay belongs to — only this pet's, as a visit's own
                // appointment is. This table holds no charges and no materials of
                // its own: they are that visit's, and so is the bill.
                'record_id' => ['type' => 'fk', 'ref' => 'clinical_history', 'label' => 'Visit', 'list' => false,
                    'depends' => 'patient_id', 'on_delete' => 'set null', 'keeps_name' => true,
                    'hint' => 'The visit this stay belongs to: its charges, the materials used and its bill are read on it.'],
                'instructions' => ['type' => 'textarea', 'label' => 'Care instructions', 'list' => false,
                    'hint' => 'The standing orders for the ward: what to give, how often, fasting.'],
                // Asked for only once the status says the animal has left, and
                // emptied again if it is put back in (the Registry's 'only_if'),
                // so the board can never hold an animal that has gone home.
                'discharged_at' => ['type' => 'datetime', 'label' => 'Discharged', 'show' => 'md', 'step' => 15,
                    'after' => 'admitted_at', 'section' => 'Discharge',
                    'only_if' => ['status' => ['discharged', 'died', 'referred']]],
                'discharge_notes' => ['type' => 'textarea', 'label' => 'Discharge summary', 'list' => false,
                    'section' => 'Discharge', 'only_if' => ['status' => ['discharged', 'died', 'referred']],
                    'hint' => 'What the owner is told at the door: how it went, what to watch for, what to give.'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        // The monitoring sheet of one stay: a line per check, several a day,
        // written on the stay's own card (shared/hospital-sheet.ts) and in no
        // menu — like a visit's materials it is part of the thing above it, and
        // it goes with it (its link cascades, where a stay's own four are only
        // cleared).
        'hospital_entries' => [
            'label' => 'Hospitalization sheet', 'singular' => 'Sheet entry',
            'menu' => false,
            'pk' => 'sheet_id', 'prefix' => 'Z', 'display' => 'checked_at',
            'order' => ['checked_at', 'desc'],
            'fields' => [
                'sheet_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'stay_id' => ['type' => 'fk', 'ref' => 'hospitalizations', 'required' => true,
                    'label' => 'Hospitalization', 'show_parent' => 'patient_id'],
                'checked_at' => ['type' => 'datetime', 'required' => true, 'label' => 'Time', 'step' => 15],
                // One decimal is how a temperature is written and read: 38,5 °C.
                'temperature_c' => ['type' => 'decimal', 'decimals' => 1, 'min' => 20, 'max' => 45,
                    'label' => 'Temp (°C)', 'show' => 'md'],
                'pulse_bpm' => ['type' => 'integer', 'min' => 0, 'max' => 400, 'label' => 'Pulse (bpm)', 'show' => 'lg'],
                'respiration_bpm' => ['type' => 'integer', 'min' => 0, 'max' => 300, 'label' => 'Respiration (/min)',
                    'show' => 'xl'],
                // The oximeter's own figure, kept with the pulse it is read with [239].
                'spo2_pct' => ['type' => 'integer', 'min' => 0, 'max' => 100, 'label' => 'SpO₂ (%)', 'show' => 'xl',
                    'hint' => 'What the pulse oximeter reads. 95–100% is normal on room air.'],
                'weight_kg' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => 9999.99,
                    'label' => 'Weight (kg)', 'show' => 'xl'],
                'food' => ['type' => 'enum', 'label' => 'Food eaten', 'show' => 'lg', 'nowrap' => true,
                    'options' => ['none' => 'Nothing', 'little' => 'A little', 'half' => 'Half', 'all' => 'All of it']],
                'urine' => ['type' => 'enum', 'list' => false,
                    'options' => ['none' => 'None', 'normal' => 'Normal', 'abnormal' => 'Abnormal']],
                'faeces' => ['type' => 'enum', 'list' => false,
                    'options' => ['none' => 'None', 'normal' => 'Normal', 'soft' => 'Soft',
                        'diarrhoea' => 'Diarrhoea', 'blood' => 'With blood']],
                'given' => ['type' => 'text', 'label' => 'What was given', 'show' => 'md',
                    'hint' => 'The dose as the ward wrote it. It moves no stock: the materials are recorded on the stay\'s visit.'],
                'veterinarian_id' => ['type' => 'fk', 'ref' => 'veterinarians', 'label' => 'By', 'show' => 'lg',
                    'on_delete' => 'set null', 'keeps_name' => true],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        // Recurring reminders: saving one (re)generates its dated rows in the
        // `notifications` table (App\Listeners\RegenerateNotifications).
        'reminders' => [
            'label' => 'Reminders', 'singular' => 'Reminder',
            'pk' => 'reminder_id', 'prefix' => 'R', 'display' => 'title',
            'order' => ['start_date', 'desc'],
            // The three 'every_…' columns read 0 on nearly every row and their titles are
            // wider than their values, so the list draws one «Repeat» column instead —
            // «every 3 months», «once» — written by the browser out of those same three
            // fields, each language saying it its own way («κάθε 3 μήνες»). The fields
            // themselves are unchanged: this is only how a list says them.
            'computed' => ['repeat' => ['label' => 'Repeat', 'kind' => 'repeat', 'after' => 'title',
                'from' => ['every_days', 'every_months', 'every_years']]],
            'validator' => NotificationService::class, // repeat interval and end date (at most 50 years)
            'fields' => [
                'reminder_id' => ['type' => 'text', 'required' => true, 'show' => 'md'],
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'show_parent' => 'owner_id'],
                'title' => ['type' => 'text', 'required' => true],
                // The vet it is for; shown with every occurrence on the dashboard. A
                // deleted vet only loses the link: the pet is still due its reminder.
                'veterinarian_id' => ['type' => 'fk', 'ref' => 'veterinarians', 'label' => 'Vet', 'on_delete' => 'set null', 'show' => 'lg'],
                'start_date' => ['type' => 'date', 'required' => true, 'label' => 'First date'],
                // Three columns of their own no longer: the list says them as one ('computed' above).
                'every_days' => ['type' => 'integer', 'min' => 0, 'max' => NotificationService::MAX_DAYS, 'default' => 0, 'label' => 'Every (days)', 'list' => false],
                'every_months' => ['type' => 'integer', 'min' => 0, 'max' => NotificationService::MAX_MONTHS, 'default' => 0, 'label' => 'Every (months)', 'list' => false],
                'every_years' => ['type' => 'integer', 'min' => 0, 'max' => NotificationService::MAX_YEARS, 'default' => 0, 'label' => 'Every (years)', 'list' => false],
                // Empty: until the end date (at most 50 years); otherwise stops after this many, whichever comes first.
                'occurrences' => ['type' => 'integer', 'min' => 1, 'max' => NotificationService::MAX_OCCURRENCES, 'label' => 'Number of times', 'show' => 'lg'],
                'until_date' => ['type' => 'date', 'label' => 'Until', 'show' => 'lg'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        // What a patient takes at home; the ones without an end date (or ending
        // today or later) show on the patient's card as current.
        'medications' => [
            'label' => 'Medications', 'singular' => 'Medication',
            'menu' => false, // added and listed on its patient (and visit)
            // Its one child is the prescription line that wrote it, which is a
            // link back to where it came from and no reason for a column.
            'related' => false,
            'pk' => 'medication_id', 'prefix' => 'T', 'display' => 'drug',
            'order' => ['start_date', 'desc'],
            'validator' => MedicationService::class, // it must end after it starts
            'fields' => [
                'medication_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'label_with_parent' => true, 'show_parent' => 'owner_id'],
                'drug' => ['type' => 'text', 'required' => true, 'label' => 'Medicine'],
                'dose' => ['type' => 'text', 'show' => 'md', 'hint' => 'e.g. 0.5 ml, ½ tablet'],
                'frequency' => ['type' => 'text', 'show' => 'md', 'hint' => 'e.g. twice a day, every 8 hours'],
                'route' => ['type' => 'enum', 'show' => 'lg', 'options' => [
                    'oral' => 'By mouth', 'injection' => 'Injection', 'topical' => 'On the skin',
                    'eye' => 'In the eye', 'ear' => 'In the ear', 'other' => 'Other']],
                'start_date' => ['type' => 'date', 'required' => true, 'label' => 'Start'],
                // Checked both ways (not_before): each calendar keeps to its side of the
                // other, and the error names whichever date was just changed.
                'end_date' => ['type' => 'date', 'label' => 'Until', 'not_before' => 'start_date', 'hint' => 'Empty: ongoing.'],
                // The visit that started it (only that patient's visits); deleting the visit keeps it.
                'record_id' => ['type' => 'fk', 'ref' => 'clinical_history', 'label' => 'Visit', 'depends' => 'patient_id', 'on_delete' => 'set null', 'list' => false],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        // Materials management (menu group 'stock'). Saving a batch or a use moves
        // the product's stock (App\Listeners\AdjustStock → StockService).
        'products' => [
            'label' => 'Materials', 'singular' => 'Material', 'group' => 'stock',
            'pk' => 'product_id', 'prefix' => 'M', 'display' => 'name', 'detail' => 'unit',
            'order' => ['name', 'asc'],
            // Its lots: «how many have I got of this, and show me» is the question
            // a materials list is read with. Not every use of it ever, nor every
            // prescription that has named it — a service's charges are left off
            // its own list for the same reason.
            'related' => ['stock_batches'],
            'validator' => StockService::class, // the barcode is a GTIN
            'fields' => [
                'product_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'name' => ['type' => 'text', 'required' => true],
                'category' => ['type' => 'enum', 'required' => true, 'show' => 'md', 'options' => [
                    'vaccine' => 'Vaccine', 'medicine' => 'Medicine', 'controlled' => 'Controlled drug',
                    'consumable' => 'Consumable', 'food' => 'Food', 'other' => 'Other']],
                // The one thing about a medicine the law reads differently, and a
                // column of its own rather than another category: a material *is* a
                // vaccine, a medicine or a controlled drug, and being an antimicrobial
                // cuts across all three. A prescription line copies it from here.
                'antimicrobial' => ['type' => 'enum', 'options' => ['no' => 'No', 'yes' => 'Yes'], 'default' => 'no',
                    'label' => 'Antimicrobial', 'show' => 'xl',
                    'hint' => 'A prescription naming an antimicrobial is valid for five days instead of three weeks.'],
                'unit' => ['type' => 'text', 'show' => 'lg'],
                // What the pack's barcode says, so a scan names the material (StockService::scan).
                'gtin' => ['type' => 'text', 'label' => 'Barcode', 'list' => false, 'nowrap' => true,
                    'hint' => 'The digits under the bars on the pack. Scanning a pack on a new batch fills it in by itself.'],
                'stock' => ['type' => 'integer', 'min' => 0, 'max' => StockService::MAX_QUANTITY, 'default' => 0, 'label' => 'In stock',
                    'hint' => 'Correct it after a count; new batches and uses in visits change it by themselves.'],
                'min_stock' => ['type' => 'integer', 'min' => 0, 'max' => StockService::MAX_QUANTITY, 'default' => 0, 'label' => 'Minimum stock', 'show' => 'md',
                    'hint' => 'The dashboard warns when the stock falls to this (0: never).'],
                // What owners may order from the portal, and at what — on the
                // material and not on a shop table of its own, so the bag on the
                // shelf is one count of stock (App\Services\ProductOrderService).
                // The validator keeps anything a prescription is needed for out.
                'portal' => ['type' => 'enum', 'options' => ['no' => 'No', 'yes' => 'Yes'], 'default' => 'no',
                    'label' => 'Owners can order it', 'section' => 'Sold in the portal', 'list' => false,
                    'hint' => 'Owners see it in the portal, with its price, and order it to collect and pay for here. Not for medicines, vaccines or anything antimicrobial.'],
                'price' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT,
                    'money' => true, 'label' => 'Selling price', 'section' => 'Sold in the portal', 'list' => false,
                    'hint' => 'What an owner pays for one, VAT included.'],
                'vat_rate' => ['type' => 'integer', 'min' => 0, 'max' => 100, 'default' => 24, 'label' => 'VAT rate (%)',
                    'section' => 'Sold in the portal', 'list' => false, 'hint' => 'The VAT already inside the price.'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'stock_batches' => [
            'label' => 'Batches', 'singular' => 'Batch', 'group' => 'stock', 'moves_stock' => true,
            'ledger' => true, // what it cost becomes an expense
            'pk' => 'batch_id', 'prefix' => 'L', 'display' => 'lot_number', 'detail' => 'expiry_date',
            'order' => ['expiry_date', 'asc'], // what goes off first is what the clinic is looking for
            // What came off this lot — the one question a lot is traced by, and
            // the controlled-drugs register's own. Not the expense it became:
            // that is the batch's own cost, read on its card.
            'related' => ['stock_usage'],
            // Dropdowns: the material follows the lot number ("LOT-7 — Αμοξικιλλίνη"),
            // which is the only thing that says what a lot is — and where the lots are
            // already narrowed to one material (a visit's use of it), it is what the
            // reader is checking they picked.
            'option_names' => 'product_id',
            'fields' => [
                'batch_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'product_id' => ['type' => 'fk', 'ref' => 'products', 'required' => true, 'label' => 'Material'],
                // Read as one thing, like a microchip: «RH0098» is never broken into
                // «RH009» and «8», whatever the column is squeezed to.
                'lot_number' => ['type' => 'text', 'required' => true, 'label' => 'Lot number', 'nowrap' => true],
                'expiry_date' => ['type' => 'date', 'label' => 'Expiry date'],
                // The delivery itself is history, read on the batch's card; what a list is
                // asked is what is left of the lot and when it goes off.
                'received_date' => ['type' => 'date', 'label' => 'Received', 'list' => false],
                'received_quantity' => ['type' => 'integer', 'required' => true, 'min' => 1, 'max' => StockService::MAX_QUANTITY, 'label' => 'Quantity received', 'list' => false],
                'quantity' => ['type' => 'integer', 'min' => 0, 'max' => StockService::MAX_QUANTITY, 'label' => 'Left',
                    'hint' => 'Empty: all of the quantity received.'],
                'total_cost' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT,
                    'label' => 'Total cost', 'show' => 'lg', 'money' => true,
                    'hint' => 'What the delivery cost, from the supplier\'s invoice. It becomes an expense, owed until you record the payment.'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'stock_usage' => [
            'label' => 'Materials used', 'singular' => 'Material used', 'group' => 'stock', 'moves_stock' => true,
            'menu' => false, // edited in its visit's form
            'pk' => 'usage_id', 'prefix' => 'U', 'display' => 'usage_id',
            'validator' => StockService::class, // a lot can't be used after its expiry date
            'fields' => [
                'usage_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                // What was used is a fact about a day, and stock that has gone does not
                // come back by tidying up the visit, the material or the lot: all three
                // links are only cleared, and the row keeps the name of each ('keeps_name')
                // — so «LOT-7 — Αμοξικιλλίνη» is still readable off a use whose lot has
                // been deleted. Both columns are therefore nullable while the fields are
                // required, as the room's is.
                'record_id' => ['type' => 'fk', 'ref' => 'clinical_history', 'required' => true, 'label' => 'Visit',
                    'show_parent' => 'patient_id', 'on_delete' => 'set null', 'keeps_name' => true],
                'product_id' => ['type' => 'fk', 'ref' => 'products', 'required' => true, 'label' => 'Material',
                    'on_delete' => 'set null', 'keeps_name' => true],
                'batch_id' => ['type' => 'fk', 'ref' => 'stock_batches', 'label' => 'Lot', 'depends' => 'product_id', 'on_delete' => 'set null',
                    'keeps_name' => true,
                    'hint' => 'The lot number goes on the visit (for the pet passport and recalls).'],
                'quantity' => ['type' => 'integer', 'required' => true, 'min' => 1, 'max' => StockService::MAX_QUANTITY, 'default' => 1],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'services' => [
            'label' => 'Services', 'singular' => 'Service', 'group' => 'accounting',
            'pk' => 'service_id', 'prefix' => 'C', 'display' => 'name', 'detail' => 'price',
            'order' => ['name', 'asc'],
            // A price list row has one child: every charge ever made from it,
            // which is what the card already leaves off for being noise, and a
            // count of it says nothing about the price.
            'related' => false,
            'fields' => [
                'service_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'name' => ['type' => 'text', 'required' => true],
                'price' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT, 'required' => true,
                    'money' => true, 'hint' => 'What it is charged at, VAT included. A bill can still change it.'],
                'vat_rate' => ['type' => 'integer', 'min' => 0, 'max' => 100, 'default' => 24, 'label' => 'VAT rate (%)', 'show' => 'lg',
                    'hint' => 'The VAT already inside the price.'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'charges' => [
            'label' => 'Charges', 'singular' => 'Charge', 'group' => 'accounting', 'ledger' => true,
            'menu' => false, // added on the visit's or the appointment's own card
            'pk' => 'charge_id', 'prefix' => 'G', 'display' => 'description',
            'validator' => ChargeService::class, // on a visit or an appointment, never both and never neither
            'fields' => [
                'charge_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                // Money charged is not undone by deleting what it was charged on: the two
                // links are only cleared and the row keeps the name of what it was about
                // («Επίσκεψη» 2026-11-03 — Λούνα), so a line is still readable after the
                // visit or the appointment has been tidied away. The 'validator' insists on
                // exactly one of the two when a charge is **saved**; a row left with
                // neither is one whose parent has gone, and is read, not refused.
                'record_id' => ['type' => 'fk', 'ref' => 'clinical_history', 'label' => 'Visit', 'show_parent' => 'patient_id',
                    'on_delete' => 'set null', 'keeps_name' => true],
                'appointment_id' => ['type' => 'fk', 'ref' => 'appointments', 'show' => 'xl', 'show_parent' => 'patient_id',
                    'on_delete' => 'set null', 'keeps_name' => true],
                'service_id' => ['type' => 'fk', 'ref' => 'services', 'label' => 'Service', 'on_delete' => 'set null', 'keeps_name' => true, 'show' => 'lg',
                    'hint' => 'From the price list; it fills in the description, the price and the VAT, which you can still change.'],
                'description' => ['type' => 'text', 'required' => true],
                'quantity' => ['type' => 'integer', 'required' => true, 'min' => 1, 'max' => StockService::MAX_QUANTITY, 'default' => 1, 'show' => 'md'],
                'price' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT, 'required' => true,
                    'label' => 'Price each', 'show' => 'md', 'money' => true, 'hint' => 'VAT included.'],
                // A percentage of the line, so the price stays the price-list one and
                // the bill still says what was taken off it.
                'discount' => ['type' => 'integer', 'min' => 0, 'max' => 100, 'default' => 0, 'label' => 'Discount (%)', 'show' => 'lg',
                    'hint' => 'Taken off the price × quantity of this line. The VAT is worked out on what is left.'],
                'vat_rate' => ['type' => 'integer', 'min' => 0, 'max' => 100, 'default' => 0, 'label' => 'VAT rate (%)', 'show' => 'xl'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'ledger_entries' => [
            'label' => 'Income and expenses', 'singular' => 'Entry', 'group' => 'accounting',
            'pk' => 'entry_id', 'prefix' => 'E', 'display' => 'description', 'detail' => 'entry_date',
            // Money is read newest first; E001… is the order the entries happened to be
            // made in, which is why the menu link used to carry this sort itself.
            'order' => ['entry_date', 'desc'],
            // A payment is recorded on the entry's own card, so a «Related» column of
            // links to a payments list adds a column and says nothing: what has been
            // paid is already here, in Paid and Status.
            'related' => false,
            'validator' => LedgerService::class, // the category has to belong to the kind
            // An entry the books wrote names what it is about, and says it in the
            // language it is being read in rather than the one it was written in.
            'describer' => LedgerService::class,
            'fields' => [
                'entry_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                // «Έσοδο» on one line, not «Έσο-δο»: two short words read down the
                // column at a glance, and the column is as wide as the longer of them.
                'kind' => ['type' => 'enum', 'required' => true, 'nowrap' => true,
                    'options' => ['income' => 'Income', 'expense' => 'Expense']],
                // Whole, like the kind above it [235]: a `td` wraps anywhere, so on a
                // narrow desktop the books were reading «03/11/202 6» and «120, 00 €».
                // A date and a figure are short enough to be given their width (§4), and
                // what then takes the wrapping is the description, which is the one column
                // here made of words and the one that should.
                'entry_date' => ['type' => 'date', 'required' => true, 'label' => 'Date', 'nowrap' => true],
                'category' => ['type' => 'enum', 'required' => true, 'show' => 'md', 'options' => [
                    'services' => 'Services', 'products' => 'Products sold', 'income_other' => 'Other income',
                    'materials' => 'Materials', 'rent' => 'Rent', 'salaries' => 'Salaries', 'utilities' => 'Utilities',
                    'equipment' => 'Equipment', 'tax' => 'Taxes and duties', 'expense_other' => 'Other expenses']],
                'description' => ['type' => 'text', 'required' => true,
                    'hint' => 'An entry the books wrote themselves names its own visit, appointment or delivery, and is read in each language, so what you type here shows only once that record is gone.'],
                'amount' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT, 'required' => true,
                    'money' => true, 'nowrap' => true,
                    'hint' => 'VAT included. On a visit\'s or a batch\'s own entry it is worked out from the charges or the delivery, and typing over it is undone the next time one of those changes.'],
                'vat_amount' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT, 'label' => 'VAT',
                    'money' => true, 'list' => false, 'hint' => 'The VAT inside the amount.'],
                // The two the books keep themselves: what has been paid against the
                // entry and whether anything is still owed. They are read here and
                // taken below, on the payments block — money moves by a payment
                // being recorded, never by this card being typed into, so a figure
                // typed over here would have been undone by the next payment anyway.
                'paid_amount' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT, 'label' => 'Paid',
                    'show' => 'lg', 'money' => true, 'nowrap' => true, 'readonly' => true, 'default' => '0.00',
                    'hint' => 'What has been paid against this entry. The payments below are what move it.'],
                'status' => ['type' => 'enum', 'required' => true, 'readonly' => true, 'default' => 'unpaid', 'options' => [
                    'unpaid' => 'Owed', 'partly' => 'Partly paid', 'paid' => 'Paid'],
                    'hint' => 'Follows the payments by itself. Settle an entry nothing was really paid on with a payment of method «Written off».'],
                'owner_id' => ['type' => 'fk', 'ref' => 'owners', 'label' => 'Debtor', 'show' => 'md', 'show_contact' => true,
                    'on_delete' => 'set null',
                    'hint' => 'Who owes it — on income from a visit, the animal\'s owner.'],
                // What the entry was **about**, read on its card and on no list [235].
                // Eleven columns is three past where a list stops showing more and starts
                // showing the same data worse (§4), and these three are the ones to go:
                // the money, the day, the debtor and whether it is owed are what the books
                // are read down a column for, while which visit or which delivery a line
                // came from is a question asked of one line at a time — and the entry's
                // own description already names it («Επίσκεψη 2026-11-03 — Λούνα»,
                // LedgerService's describer). Empty on a typed-in entry, too, which is the
                // other half of the cost: three columns of blank down most of the page.
                'record_id' => ['type' => 'fk', 'ref' => 'clinical_history', 'label' => 'Visit', 'on_delete' => 'set null', 'list' => false],
                'appointment_id' => ['type' => 'fk', 'ref' => 'appointments', 'on_delete' => 'set null', 'list' => false],
                'batch_id' => ['type' => 'fk', 'ref' => 'stock_batches', 'label' => 'Batch', 'on_delete' => 'set null', 'list' => false],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'payments' => [
            'label' => 'Payments', 'singular' => 'Payment', 'group' => 'accounting', 'ledger' => true,
            'menu' => false, // recorded on the entry it pays
            'pk' => 'payment_id', 'prefix' => 'K', 'display' => 'paid_on',
            'order' => ['paid_on', 'desc'],
            // No validator: a payment larger than the bill is a deposit, which is a real
            // thing, and what is owed is read as GREATEST(amount - paid_amount, 0), so it
            // can never eat into another bill's debt (App\Repositories\AccountingRepository).
            'fields' => [
                'payment_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'entry_id' => ['type' => 'fk', 'ref' => 'ledger_entries', 'required' => true, 'label' => 'Entry'],
                'paid_on' => ['type' => 'date', 'required' => true, 'label' => 'Paid on'],
                'amount' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0.01, 'max' => LedgerService::MAX_AMOUNT,
                    'required' => true, 'money' => true],
                'method' => ['type' => 'enum', 'required' => true, 'show' => 'md', 'options' => [
                    'cash' => 'Cash', 'card' => 'Card', 'bank' => 'Bank transfer', 'write_off' => 'Written off', 'other' => 'Other'],
                    'hint' => 'Written off closes a balance nobody is going to pay: it settles the entry and counts in no takings.'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        /*
         * An owner's order from the portal, to collect and pay for at the clinic
         * (App\Services\ProductOrderService). Written by the owner and answered
         * by the clinic, so nothing on it is typed but the clinic's own note:
         * the state moves by the card's buttons, which are what move the stock
         * and write the books, exactly once. The lines are copies of what was
         * ordered at the price it was ordered at, read on the card.
         */
        'product_orders' => [
            // In the main menu with its counter, beside the appointment requests:
            // the other thing owners send in, and read as often.
            'label' => 'Portal orders', 'singular' => 'Portal order',
            // Only an owner places one; the clinic answers it.
            'insertable' => false,
            'pk' => 'order_id', 'prefix' => 'F', 'display' => 'ordered_at', 'detail' => 'owner_id',
            // Oldest first: the waiting ones are a queue, served in turn.
            'order' => ['ordered_at', 'asc'],
            // As the appointment requests: what is waiting above, the rest below
            // newest first.
            'queue' => ['column' => 'status', 'value' => 'pending', 'rest' => 'Answered'],
            'option_names' => 'owner_id',
            'related' => false,
            'fields' => [
                'order_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'ordered_at' => ['type' => 'datetime', 'label' => 'Ordered', 'readonly' => true, 'nowrap' => true],
                'owner_id' => ['type' => 'fk', 'ref' => 'owners', 'required' => true, 'label' => 'Owner', 'show_contact' => true,
                    'readonly' => true, 'on_delete' => 'set null', 'keeps_name' => true],
                'status' => ['type' => 'enum', 'required' => true, 'readonly' => true, 'default' => 'pending',
                    'options' => ['pending' => 'Pending', 'ready' => 'Ready to collect', 'collected' => 'Picked up',
                        'declined' => 'Declined', 'withdrawn' => 'Withdrawn'], 'show' => 'md'],
                'total' => ['type' => 'decimal', 'decimals' => 2, 'min' => 0, 'max' => LedgerService::MAX_AMOUNT,
                    'money' => true, 'readonly' => true, 'default' => '0.00', 'nowrap' => true,
                    'hint' => 'What the owner was told it comes to, VAT included, at the prices of the day they ordered.'],
                'message' => ['type' => 'text', 'readonly' => true, 'label' => 'From the owner', 'show' => 'lg'],
                // The entry in the books handing it over wrote.
                'entry_id' => ['type' => 'fk', 'ref' => 'ledger_entries', 'label' => 'Entry', 'list' => false,
                    'readonly' => true, 'on_delete' => 'set null'],
                'note' => ['type' => 'textarea', 'list' => false, 'label' => 'Note',
                    'hint' => 'For the clinic. The owner never reads it.'],
            ],
        ],
        /*
         * The prescription (κτηνιατρική συνταγή) and the medicines on it. Last
         * in the file because a medicine may point at a material and the tables
         * are in dependency order; in the menu it reads after the appointments,
         * which is where a clinic looks for it.
         *
         * It is a **document**, not a note: what the law asks for whenever a
         * prescription-only medicine is supplied rather than given by the vet on
         * the spot (Reg. (EU) 2019/6 art. 34 and 105), with thirteen things it
         * must carry and five years to be kept. So its fields are those thirteen
         * and not what would be handy — the owner's address and the vet's licence
         * number are read off their own records, and the rest is here.
         *
         * Nothing of it reaches the state's platform, which is for food-producing
         * animals alone and lets no software in: for one of those the prescription
         * is issued on gov.gr and only its code is written down here.
         */
        'prescriptions' => [
            'label' => 'Prescriptions', 'singular' => 'Prescription',
            // Written and read on the animal's own card, like its visits and what
            // it takes at home, so it is not in the menu either: a prescription
            // follows an examination of one animal and is looked up for one
            // animal. The way in that does not go through a pet — a pharmacy
            // ringing about «Q014» — is the search box, which this table is in
            // (App\Services\SearchService).
            'menu' => false,
            'pk' => 'prescription_id', 'prefix' => 'Q', 'display' => 'issued_on',
            'order' => ['issued_on', 'desc'],
            // As a visit's: the pet and its owner follow the date, a bare date
            // naming a prescription no better than it names a visit.
            'option_names' => 'patient_id',
            // The medicines are written on the prescription's own card, so a
            // «Related» column of links to a list of them would say nothing.
            'related' => false,
            // Saving or deleting one works its validity out again from the
            // medicines on it (App\Listeners\StampValidity), as 'ledger' keeps
            // an entry's paid amount — so the date is right whether the card,
            // the generic API or an import wrote the row.
            'validity' => true,
            // How long it is good for, which the law and not the clinic decides:
            // said once it is saved (App\Services\PrescriptionService).
            'warner' => PrescriptionService::class,
            'fields' => [
                'prescription_id' => ['type' => 'text', 'required' => true, 'show' => 'md'],
                // As on a visit: deleting the pet, the vet or the visit only clears
                // the link and the row keeps the name, because what was prescribed
                // has to go on saying what it was for and who signed for it.
                'patient_id' => ['type' => 'fk', 'ref' => 'patients', 'required' => true, 'label_with_parent' => true,
                    'show_parent' => 'owner_id', 'on_delete' => 'set null', 'keeps_name' => true],
                'veterinarian_id' => ['type' => 'fk', 'ref' => 'veterinarians', 'required' => true, 'label' => 'Vet',
                    'show' => 'lg', 'on_delete' => 'set null', 'keeps_name' => true,
                    'hint' => 'Who prescribed it. Their licence number is printed from their own record.'],
                // The visit it was written at — only that pet's, as a visit's own
                // appointment is. A prescription follows a clinical examination
                // (art. 105(3)), so the visit is what it hangs off.
                'record_id' => ['type' => 'fk', 'ref' => 'clinical_history', 'label' => 'Visit', 'list' => false,
                    'depends' => 'patient_id', 'on_delete' => 'set null', 'keeps_name' => true],
                'issued_on' => ['type' => 'date', 'required' => true, 'label' => 'Issued on', 'past' => true],
                // Worked out from the medicines, never typed: five days when one of
                // them is an antimicrobial, three weeks otherwise.
                'valid_until' => ['type' => 'date', 'label' => 'Valid until', 'show' => 'md', 'readonly' => true,
                    'hint' => 'The law sets it: five days from the day it was issued when a medicine on it is an antimicrobial, three weeks otherwise.'],
                'cascade_use' => ['type' => 'enum', 'options' => ['no' => 'No', 'yes' => 'Yes'], 'default' => 'no',
                    'label' => 'Under the cascade', 'list' => false,
                    'hint' => 'A medicine used outside its authorisation (Reg. 2019/6 art. 112–114). The printed prescription then says so.'],
                'state_code' => ['type' => 'text', 'label' => 'gov.gr prescription code', 'list' => false,
                    'section' => 'For food-producing animals',
                    'hint' => 'For a food-producing animal the prescription is issued on gov.gr; write its code here. VetPal sends nothing there.'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
        'prescription_items' => [
            'label' => 'Prescribed medicines', 'singular' => 'Prescribed medicine',
            'menu' => false, // written on the prescription's own card
            'pk' => 'item_id', 'prefix' => 'N', 'display' => 'medicine',
            // Its prescription's validity turns on the antimicrobial answer
            // below, so saving or deleting one works that date out again; the
            // stored row comes with it, so a medicine moved from one
            // prescription to another is worked out on both.
            'validity' => true,
            'fields' => [
                'item_id' => ['type' => 'text', 'required' => true, 'show' => 'xl'],
                'prescription_id' => ['type' => 'fk', 'ref' => 'prescriptions', 'required' => true, 'label' => 'Prescription',
                    'show_parent' => 'patient_id'],
                // The material it came off the shelf as, where the clinic stocks it:
                // it fills in the name and whether it is an antimicrobial, and the
                // line keeps both either way, so a prescription still reads once the
                // material has been tidied away.
                'product_id' => ['type' => 'fk', 'ref' => 'products', 'label' => 'Material', 'list' => false,
                    'on_delete' => 'set null', 'keeps_name' => true,
                    'hint' => 'From the materials, if you stock it: it fills in the name and the antimicrobial answer. A medicine you do not stock needs none.'],
                'medicine' => ['type' => 'text', 'required' => true, 'label' => 'Medicine'],
                'form' => ['type' => 'text', 'label' => 'Form', 'show' => 'md', 'hint' => 'e.g. tablets, suspension, injection'],
                'strength' => ['type' => 'text', 'label' => 'Strength', 'show' => 'md', 'hint' => 'e.g. 250 mg, 50 mg/ml'],
                'quantity' => ['type' => 'text', 'label' => 'Quantity', 'show' => 'lg',
                    'hint' => 'What is handed over or dispensed: «2 boxes of 20 tablets», «1 vial»'],
                'dose' => ['type' => 'text', 'show' => 'lg', 'hint' => 'e.g. 0.5 ml, ½ tablet'],
                'frequency' => ['type' => 'text', 'list' => false, 'hint' => 'e.g. twice a day, every 8 hours'],
                'route' => ['type' => 'enum', 'list' => false, 'options' => [
                    'oral' => 'By mouth', 'injection' => 'Injection', 'topical' => 'On the skin',
                    'eye' => 'In the eye', 'ear' => 'In the ear', 'other' => 'Other']],
                'days' => ['type' => 'integer', 'min' => 1, 'max' => 365, 'label' => 'For (days)', 'list' => false,
                    'hint' => 'How long the course lasts. Empty: until it is finished.'],
                // What the whole prescription's validity turns on.
                'antimicrobial' => ['type' => 'enum', 'options' => ['no' => 'No', 'yes' => 'Yes'], 'default' => 'no',
                    'label' => 'Antimicrobial', 'show' => 'xl',
                    'hint' => 'Yes makes the prescription valid for five days instead of three weeks.'],
                'withdrawal_period' => ['type' => 'text', 'label' => 'Withdrawal period', 'list' => false,
                    'section' => 'For food-producing animals',
                    'hint' => 'For a food-producing animal the prescription must say it, even when it is zero.'],
                'warnings' => ['type' => 'text', 'label' => 'Warnings', 'list' => false,
                    'hint' => 'Anything the owner must be told: keep away from cats, do not give with food…'],
                // The one tick that writes somewhere else: saving the prescription
                // also puts this medicine among what the animal takes at home.
                // **Ticked to begin with**, because that is what a prescription is
                // for: the medicine is supplied rather than given here, so the
                // animal takes it at home by definition, and the line that is the
                // exception is a click away. The renewal of a medication is the
                // one line that opens with it off (shared/prescription-items.ts) —
                // what it renews is already on the list, and a second row of the
                // same drug is not what anybody asked for.
                'add_to_medications' => ['type' => 'enum', 'options' => ['no' => 'No', 'yes' => 'Yes'], 'default' => 'yes',
                    'label' => 'Add to the medications', 'list' => false,
                    'hint' => 'Yes: saving the prescription also records it as something the animal takes at home.'],
                // The medication the tick above made, once it has been made: what
                // keeps a second save from making a second one, and a link worth
                // reading. The app writes it and nothing types into it; deleting
                // the medication only clears it, so the tick will make another.
                'medication_id' => ['type' => 'fk', 'ref' => 'medications', 'label' => 'Medication', 'list' => false,
                    'readonly' => true, 'on_delete' => 'set null'],
                'notes' => ['type' => 'textarea', 'list' => false],
            ],
        ],
    ];

    /**
     * TABLES, typed as a whole (rather than as each table's literal values),
     * for code that looks at fields any table may or may not have.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function tables(): array
    {
        return self::TABLES;
    }

    /** Metadata for one table; null if unknown. */
    public static function get(string $table): ?array
    {
        return self::TABLES[$table] ?? null;
    }

    /**
     * The field of $table holding an address that has to be confirmed before
     * anything is sent to it (owners.email), or null for a table with none.
     * One per table: what would a second one be, and whose link?
     */
    public static function confirmField(string $table): ?string
    {
        foreach (self::TABLES[$table]['fields'] ?? [] as $col => $f) {
            if (! empty($f['confirm'])) {
                return $col;
            }
        }

        return null;
    }

    /**
     * The column a row keeps the name of a linked record in, once that record
     * is gone: 'patient_id' → 'patient_name' (the Registry's 'keeps_name').
     * Derived from the field's own name, so it is as safe an identifier as the
     * field is (checkIdentifiers) and no table has to spell it out.
     */
    public static function keptName(string $column): string
    {
        return preg_replace('/_id$/', '', $column).'_name';
    }

    /**
     * The links of $table that keep the name of what they pointed at:
     * [column => the column it is kept in]. Empty for a table outside the
     * Registry (notifications, attachments), which keeps none.
     *
     * @return array<string, string>
     */
    public static function keptNames(string $table): array
    {
        $out = [];
        foreach (self::TABLES[$table]['fields'] ?? [] as $col => $f) {
            if (! empty($f['keeps_name'])) {
                $out[$col] = self::keptName($col);
            }
        }

        return $out;
    }

    /**
     * The column a list can be narrowed to a period by — «από … έως …» — which
     * is the table's own `order` when that is a date or a datetime: the day a
     * list of **events** is read by and sorted by, and the one question a
     * calendar cannot answer (a month, a quarter, last year).
     *
     * Null for a list ordered by a name — owners, materials, the price list —
     * where a period would mean nothing. So a table gets the two date boxes by
     * being ordered by its date, and nothing else has to know.
     */
    public static function periodColumn(string $table): ?string
    {
        $column = self::TABLES[$table]['order'][0] ?? null;
        $type = $column === null ? null : (self::TABLES[$table]['fields'][$column]['type'] ?? null);

        return in_array($type, ['date', 'datetime'], true) ? $column : null;
    }

    /**
     * **How a row of this table is named to the reader** [294], as SQL on the
     * alias given (none: the table's own columns): its display column, or the
     * English one where the table keeps one (`display_en`) and English is what
     * is being read, falling back to the stored name for a row that has no
     * English one — a species a clinic added itself.
     *
     * Species and breeds ship with both names (database/data/reference_data.php;
     * the English ones were put there so a CSV written in English could be
     * matched on import), and a clinic reading the app in English was still
     * shown «Σκύλος» on every patient, in every dropdown and in every document.
     *
     * It is the **name as another record shows it** and nothing else: the
     * species list and the species card go on reading the stored columns, both
     * of which they draw side by side, because that is what the clinic typed
     * and what its next save writes back. Every identifier in it comes from
     * this file, which is what makes it safe to hand to `selectRaw`.
     */
    public static function nameSql(string $table, ?string $alias = null): string
    {
        $m = self::get($table);
        $at = $alias === null ? '' : '`'.$alias.'`.';
        $display = $at.'`'.$m['display'].'`';
        $english = self::englishName($table);

        return $english === null ? $display : "coalesce(nullif($at`$english`, ''), $display)";
    }

    /**
     * The English name column of $table, or null — which is **every** table
     * for a reader who is not reading English, and every table but species and
     * breeds for one who is. A query asks this first and stays exactly the
     * query it was where the answer is null: there is no point in raw SQL for
     * a name no language changes.
     */
    public static function englishName(string $table): ?string
    {
        return app()->getLocale() === 'en' ? (self::get($table)['display_en'] ?? null) : null;
    }

    /**
     * Where a row of this table **stops**, for a table whose rows last — the
     * Registry's `period_end` [284]. A period then narrows by the whole span
     * (RecordRepository::paginate): the row began before the period ended and
     * had not ended before it began, an empty end meaning it is still going.
     *
     * Null for every other table, where a row is a moment and the one column
     * answers both bounds: a visit happened on its day.
     */
    public static function periodEnd(string $table): ?string
    {
        $column = self::TABLES[$table]['period_end'] ?? null;
        $type = $column === null ? null : (self::TABLES[$table]['fields'][$column]['type'] ?? null);

        return in_array($type, ['date', 'datetime'], true) ? $column : null;
    }

    /**
     * The children a list row's «Related» column links to, with their counts:
     * all of them by default, none where the table says `related` false, and
     * exactly those it names where it gives a list (see the note above).
     * [childTable => fkColumn].
     */
    public static function relatedChildren(string $table): array
    {
        $related = self::TABLES[$table]['related'] ?? true;
        if ($related === false) {
            return [];
        }
        $children = self::children($table);

        return is_array($related) ? array_intersect_key($children, array_flip($related)) : $children;
    }

    /** Tables that reference $table: [childTable => fkColumn]. */
    public static function children(string $table): array
    {
        $out = [];
        foreach (self::TABLES as $t => $m) {
            foreach ($m['fields'] as $col => $f) {
                if ($f['type'] === 'fk' && $f['ref'] === $table) {
                    $out[$t] = $col;
                }
            }
        }

        return $out;
    }

    /** Column title in the current locale, e.g. 'patient_id' → 'Patient' / 'Ασθενής'. */
    public static function fieldLabel(string $table, string $col): string
    {
        $f = self::TABLES[$table]['fields'][$col] ?? [];
        $name = ($f['type'] ?? '') === 'fk' ? preg_replace('/_id$/', '', $col) : $col;

        return __($f['label'] ?? ucwords(str_replace('_', ' ', $name)));
    }

    public static function tableLabel(string $table): string
    {
        $label = self::TABLES[$table]['label'];

        return Lang::has("table:$label") ? __("table:$label") : __($label);
    }

    public static function singular(string $table): string
    {
        return __(self::TABLES[$table]['singular']);
    }

    /** The label of an option code in the current locale. */
    public static function enumLabel(array $field, string $code): string
    {
        return isset($field['options'][$code]) ? __($field['options'][$code]) : $code;
    }

    /**
     * Table and column names are the only SQL built from strings rather than
     * bound parameters, and all come from TABLES. Refuse to run if any is not
     * a plain identifier, so no edit here can turn into SQL injection.
     */
    public static function checkIdentifiers(): void
    {
        $names = [];
        foreach (self::tables() as $table => $m) {
            array_push($names, $table, $m['pk'], $m['display'], ...array_keys($m['fields']), ...($m['contact'] ?? []),
                ...array_filter([$m['option_with'] ?? null]));
            if (isset($m['detail'])) {
                $names[] = $m['detail'];
            }
            foreach ($m['fields'] as $f) {
                array_push($names, ...array_filter([$f['ref'] ?? null, $f['depends'] ?? null, $f['show_parent'] ?? null]));
            }
        }
        foreach ($names as $n) {
            if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/', $n)) {
                throw new LogicException("Unsafe SQL identifier in Registry: $n");
            }
        }
    }
}
