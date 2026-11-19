<?php

namespace App\Services;

use App\Events\Acted;
use App\Events\RecordSaved;
use App\Exceptions\RecordException;
use App\Http\Middleware\SetLocale;
use App\Repositories\ImportRepository;
use App\Repositories\RecordRepository;
use App\Support\DbErrors;
use App\Support\ImportFile;
use App\Support\Registry;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;
use ZipArchive;

/**
 * Importing data exported by other veterinary software, in two steps:
 *
 * 1. analyze(): read the CSV / Excel file, keep it for an hour, and suggest
 *    which VetPal table it fills and which field each column is — a matching
 *    remembered for files with the same columns first, else by recognising
 *    column names (VetPal's labels in every language, and common names other
 *    programs use: "Ονοματεπώνυμο", "Client", "Κινητό", "ΑΦΜ", "Chip"…).
 * 2. run(): import every row with the chosen matching, through the same
 *    validation as the forms. Linked records by code or by name (an owner
 *    by name, species / breed by Greek or English name); dates as YYYY-MM-DD
 *    (European ones like 21/10/2026 also understood); rows with a code keep
 *    it as their VetPal ID (so a later file can refer to them) and update the
 *    record if it exists.
 *
 * Matching targets are field names, or "field:name" to find a linked
 * record by its name. template() gives an empty Excel file per table whose
 * column titles match back by themselves.
 */
class ImportService
{
    /**
     * What can be imported (stock is left out: imported quantities would bypass
     * its movements).
     *
     * Prescriptions are left out too, and for a reason of their own: a
     * prescription is a document the clinic issued, not a list it types in from
     * a spreadsheet, and two of its columns are the app's own — the validity the
     * law sets and the medication a ticked line made — so a file could not carry
     * them back unchanged, which is what this export promises. They are read in
     * the app and nowhere else.
     */
    public const TABLES = ['owners', 'patients', 'veterinarians', 'appointments', 'clinical_history', 'medications'];

    public const MAX_BYTES = 20 * 1024 * 1024;

    private const EXTENSIONS = ['csv', 'txt', 'xlsx', 'xls', 'ods'];

    /** A zip (VetPal's own export, or another program's): at most this many files, and this big unpacked. */
    public const ZIP_MAX_FILES = 50;

    public const ZIP_MAX_BYTES = 100 * 1024 * 1024;

    private const STAGING = 'imports';

    private const STAGING_HOURS = 1;

    private const MAX_ERRORS = 100;

    /** A row's code is that stored record only if these agree (compared when the file has them). */
    private const IDENTITY = [
        'owners' => ['name'],
        'patients' => ['name'],
        'veterinarians' => ['name'],
        'appointments' => ['patient_id'],
        'clinical_history' => ['patient_id'],
        'medications' => ['patient_id', 'drug'],
    ];

    /**
     * A row without a code is a record already in VetPal when all of the first
     * fields match, and the second ones too where the file has them (owners:
     * any one of them — a namesake with other contact details is someone else).
     */
    private const SAME_RECORD = [
        'owners' => [['name'], ['phone', 'vat_number', 'email']],
        'patients' => [['name', 'owner_id'], []],
        'veterinarians' => [['name'], ['license_number']],
        'appointments' => [['patient_id', 'start_time'], []],
        'clinical_history' => [['patient_id', 'visit_date'], ['complaint', 'diagnosis']],
        'medications' => [['patient_id', 'drug', 'start_date'], []],
    ];

    /** File names that tell the table ("clients.csv", "ζώα.xlsx"), besides its label in every language. Folded. */
    private const FILE_NAMES = [
        'owners' => ['clients', 'customers', 'owners', 'πελατεσ', 'πελατολογιο', 'ιδιοκτητεσ'],
        'patients' => ['pets', 'animals', 'patients', 'ζωα', 'κατοικιδια', 'ασθενεισ'],
        'veterinarians' => ['vets', 'doctors', 'veterinarians', 'κτηνιατροι', 'γιατροι'],
        'appointments' => ['appointments', 'bookings', 'calendar', 'ραντεβου', 'ημερολογιο'],
        'clinical_history' => ['history', 'visits', 'records', 'ιστορικο', 'επισκεψεισ'],
        'medications' => ['medications', 'medicines', 'prescriptions', 'φαρμακα', 'αγωγεσ', 'συνταγεσ'],
    ];

    /**
     * Column names other programs use, by table ('*': any) and target.
     * Compared folded: lower case, no accents, punctuation as spaces.
     */
    private const SYNONYMS = [
        '*' => [
            'email' => ['email', 'e mail', 'mail', 'ηλεκτρονικο ταχυδρομειο'],
            'phone' => ['phone', 'telephone', 'tel', 'mobile', 'cell', 'phone number', 'τηλεφωνο', 'τηλ', 'κινητο', 'τηλεφωνο επικοινωνιας'],
            'address' => ['address', 'street', 'διευθυνση', 'οδος'],
            'landline' => ['landline', 'home phone', 'phone 2', 'σταθερο', 'σταθερο τηλεφωνο', 'τηλεφωνο οικιας'],
            'municipality' => ['municipality', 'city', 'town', 'δημος', 'πολη', 'περιοχη', 'municipio', 'comune'],
            'postal_code' => ['postal code', 'postcode', 'zip', 'zip code', 'τκ', 'ταχυδρομικος κωδικας', 'codigo postal', 'cap'],
            'notes' => ['notes', 'note', 'comments', 'remarks', 'σημειωσεις', 'παρατηρησεις', 'σχολια'],
            'owner_id' => ['owner id', 'client id', 'owner code', 'client code', 'customer id', 'κωδικος πελατη', 'κωδικος ιδιοκτητη'],
            'owner_id:name' => ['owner', 'client', 'customer', 'owner name', 'client name', 'customer name', 'πελατης', 'ιδιοκτητης', 'ονομα πελατη', 'ονοματεπωνυμο ιδιοκτητη', 'ονοματεπωνυμο πελατη'],
            // On appointments, visits…: the patient's owner, beside the patient's name.
            'patient_id:with' => ['owner', 'client', 'customer', 'owner name', 'client name', 'customer name', 'πελατης', 'ιδιοκτητης', 'ονομα πελατη', 'ονοματεπωνυμο ιδιοκτητη', 'ονοματεπωνυμο πελατη', 'ονοματεπωνυμο'],
            'patient_id' => ['patient id', 'pet id', 'animal id', 'patient code', 'κωδικος ασθενους', 'κωδικος ζωου'],
            'patient_id:name' => ['patient', 'pet', 'animal', 'pet name', 'animal name', 'ασθενης', 'ζωο', 'κατοικιδιο', 'ονομα ζωου'],
            'species_id:name' => ['species', 'animal type', 'kind', 'ειδος', 'ειδος ζωου'],
            'breed_id:name' => ['breed', 'ρατσα', 'φυλη'],
            'veterinarian_id:name' => ['vet', 'veterinarian', 'doctor', 'κτηνιατρος', 'γιατρος'],
        ],
        'owners' => [
            'owner_id' => ['id', 'code', 'κωδικος'],
            'name' => ['name', 'full name', 'client', 'customer', 'owner', 'ονομα', 'ονοματεπωνυμο', 'πελατης', 'επωνυμια'],
            'vat_number' => ['vat', 'vat number', 'vat no', 'afm', 'αφμ', 'tax id', 'tin'],
        ],
        'patients' => [
            'patient_id' => ['id', 'code', 'κωδικος'],
            'owner_id:name' => ['full name', 'ονοματεπωνυμο'], // on a pets list: the owner's
            'name' => ['name', 'pet name', 'animal name', 'pet', 'ονομα', 'ονομα ζωου'],
            'sex' => ['sex', 'gender', 'φυλο'],
            'sterilized' => ['sterilized', 'sterilised', 'neutered', 'spayed', 'castrated', 'στειρωμενο', 'στειρωμενη', 'στειρωση', 'στειρωσεις',
                'esterilizado', 'esterilizada', 'sterilizzato', 'sterilizzata'],
            'date_of_birth' => ['date of birth', 'birth date', 'birthdate', 'birthday', 'dob', 'born', 'ημερομηνια γεννησης', 'γεννηση', 'γεννηθηκε'],
            'microchip' => ['microchip', 'chip', 'chip number', 'chip no', 'μικροτσιπ', 'τσιπ', 'αριθμος τσιπ'],
            'sterilized_on' => ['sterilization date', 'sterilisation date', 'date sterilized', 'neutered on', 'spayed on', 'ημερομηνια στειρωσης', 'στειρωθηκε'],
            'color' => ['color', 'colour', 'coat color', 'coat colour', 'χρωμα', 'χρωματισμος', 'χρωμα τριχωματος', 'colore'],
            'mother_microchip' => ['mother microchip', 'dam microchip', 'mothers microchip', 'μικροτσιπ μητερας', 'τσιπ μητερας'],
            'rabies_vaccinated_on' => ['rabies', 'rabies vaccine', 'rabies vaccination', 'last rabies vaccination', 'αντιλυσσικο', 'αντιλυσσικος εμβολιασμος', 'εμβολιο λυσσας'],
            'died_on' => ['date of death', 'died', 'died on', 'death', 'ημερομηνια θανατου', 'θανατος', 'πεθανε'],
            'passport_number' => ['passport', 'passport number', 'passport no', 'pet passport', 'διαβατηριο', 'αριθμος διαβατηριου', 'pasaporte', 'passaporto'],
        ],
        'veterinarians' => [
            'veterinarian_id' => ['id', 'code', 'κωδικος'],
            'name' => ['name', 'full name', 'ονομα', 'ονοματεπωνυμο'],
            'license_number' => ['license', 'license number', 'licence', 'αριθμος μητρωου', 'αρ μητρωου', 'μητρωο'],
        ],
        'appointments' => [
            'start_time' => ['date', 'start', 'start time', 'date time', 'appointment', 'ημερομηνια', 'ωρα', 'ραντεβου', 'εναρξη'],
            'end_time' => ['end', 'end time', 'ληξη'],
            'reason' => ['reason', 'purpose', 'description', 'αιτια', 'λογος', 'περιγραφη'],
        ],
        'clinical_history' => [
            'visit_date' => ['date', 'visit date', 'visit', 'ημερομηνια', 'επισκεψη', 'ημερομηνια επισκεψης'],
            'weight_kg' => ['weight', 'weight kg', 'kg', 'kilos', 'peso', 'peso kg', 'βαρος', 'βαρος kg', 'κιλα'],
            'complaint' => ['complaint', 'reason', 'symptoms', 'αιτια', 'συμπτωματα', 'ενοχληση'],
            'diagnosis' => ['diagnosis', 'διαγνωση'],
            'treatment' => ['treatment', 'therapy', 'θεραπεια', 'αγωγη'],
        ],
        'medications' => [
            'drug' => ['drug', 'medicine', 'medication', 'φαρμακο', 'σκευασμα'],
            'dose' => ['dose', 'dosage', 'δοσολογια', 'δοση'],
            'frequency' => ['frequency', 'συχνοτητα'],
            'start_date' => ['start', 'start date', 'from', 'εναρξη', 'απο'],
            'end_date' => ['end', 'end date', 'to', 'until', 'ληξη', 'εως'],
        ],
    ];

    public function __construct(
        private ImportRepository $imports,
        private RecordRepository $records,
        private RecordService $service,
    ) {}

    /**
     * Step 1: read the file and suggest a matching.
     *
     * @return array{token: string, file: string, rows: int, columns: array, tables: array, suggestion: array}
     *
     * @throws RecordException 422 not readable
     */
    public function analyze(mixed $file): array
    {
        if (! $file instanceof UploadedFile) {
            throw new RecordException([__('Choose a file to upload.')]);
        }
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if (! $file->isValid()) {
            throw new RecordException([__(':file: upload failed', ['file' => $name])]);
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new RecordException([__(':file: the file is larger than :max MB', ['file' => $name, 'max' => self::MAX_BYTES / 1024 / 1024])]);
        }
        if (! in_array(strtolower($file->getClientOriginalExtension()), self::EXTENSIONS, true)) {
            throw new RecordException([__(':file: only CSV or Excel files can be imported', ['file' => $name])]);
        }

        return $this->analyzeFile($file->getRealPath(), $name);
    }

    /**
     * Step 1 for a zip: each CSV / Excel file in it read and matched as if
     * uploaded by itself. A file that can't be read is reported and the rest
     * go on; folders inside are read through, other files passed over.
     *
     * @return array{files: array<int, array>, errors: string[], skipped: int, empty: string[]}
     *
     * @throws RecordException 422 not a readable zip, too big unpacked, or nothing to import in it
     */
    public function analyzeZip(mixed $file): array
    {
        if (! $file instanceof UploadedFile) {
            throw new RecordException([__('Choose a file to upload.')]);
        }
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if (! $file->isValid()) {
            throw new RecordException([__(':file: upload failed', ['file' => $name])]);
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new RecordException([__(':file: the file is larger than :max MB', ['file' => $name, 'max' => self::MAX_BYTES / 1024 / 1024])]);
        }
        $zip = new ZipArchive;
        if ($zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true) {
            throw new RecordException([__(':file: not a zip file that can be read', ['file' => $name])]);
        }
        try {
            $entries = [];
            $total = 0;
            $skipped = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $entry = str_replace('\\', '/', $stat['name']);
                $base = basename($entry);
                if (str_ends_with($entry, '/')) {
                    continue; // a folder: its files are entries of their own
                }
                // Excel's lock files (~$…), hidden files and the Mac's __MACOSX copies are not data.
                if (preg_match('/^(~\$|\.)/', $base) || str_starts_with($entry, '__MACOSX/')
                    || ! in_array(strtolower(pathinfo($base, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                    $skipped++;

                    continue;
                }
                $total += $stat['size'];
                $entries[] = [$i, $base, $stat['size']];
            }
            if (count($entries) > self::ZIP_MAX_FILES || $total > self::ZIP_MAX_BYTES) {
                throw new RecordException([__(':file: the zip holds more than :files files or :max MB: split it into smaller ones.',
                    ['file' => $name, 'files' => self::ZIP_MAX_FILES, 'max' => self::ZIP_MAX_BYTES / 1024 / 1024])]);
            }
            if (! $entries) {
                throw new RecordException([__(':file: the zip has no CSV or Excel files.', ['file' => $name])]);
            }

            $files = [];
            $errors = [];
            $empty = [];
            foreach ($entries as [$i, $base, $size]) {
                if ($size > self::MAX_BYTES) {
                    $errors[] = __(':file: the file is larger than :max MB', ['file' => $base, 'max' => self::MAX_BYTES / 1024 / 1024]);

                    continue;
                }
                // Unpacked to a temporary file of our own (an entry's path in the zip is never used),
                // copying at most one byte more than allowed, whatever size the zip claims.
                $path = tempnam(sys_get_temp_dir(), 'vetpal-zip');
                try {
                    $in = $zip->getStream($zip->getNameIndex($i));
                    $out = fopen($path, 'wb');
                    $copied = $in && $out ? stream_copy_to_stream($in, $out, self::MAX_BYTES + 1) : false;
                    $in && fclose($in);
                    $out && fclose($out);
                    if ($copied === false || $copied > self::MAX_BYTES) {
                        $errors[] = __(':file: the file is larger than :max MB', ['file' => $base, 'max' => self::MAX_BYTES / 1024 / 1024]);

                        continue;
                    }
                    // A list with nothing in it (an empty one, exported) is nothing to import: passed over, counted.
                    if ($analysis = $this->analyzeFile($path, $base, emptyIsNothing: true)) {
                        $files[] = $analysis;
                    } else {
                        $empty[] = $base;
                    }
                } catch (RecordException $e) {
                    array_push($errors, ...$e->errors);
                } finally {
                    @unlink($path);
                }
            }
        } finally {
            $zip->close();
        }

        return ['files' => $files, 'errors' => $errors, 'skipped' => $skipped, 'empty' => $empty];
    }

    /**
     * Read a CSV / Excel file, keep it for step 2 and suggest a matching (see
     * analyze()); with $emptyIsNothing, null for a file with no rows.
     */
    private function analyzeFile(string $path, string $name, bool $emptyIsNothing = false): ?array
    {
        try {
            $table = ImportFile::read($path, $name);
        } catch (RuntimeException $e) {
            if ($emptyIsNothing && $e->getCode() === ImportFile::NO_ROWS) {
                return null;
            }
            throw new RecordException(["$name: ".$e->getMessage()]);
        }

        $this->forgetOldFiles();
        $token = Str::uuid()->toString();
        Storage::disk('local')->put(self::STAGING."/$token.json", json_encode(['file' => $name, 'user' => Tenant::id()] + $table, JSON_UNESCAPED_UNICODE));

        $columns = [];
        foreach ($table['columns'] as $i => $column) {
            $samples = array_values(array_unique(array_filter(array_column($table['rows'], $i), fn ($v) => $v !== '')));
            $columns[] = ['name' => $column, 'samples' => array_slice($samples, 0, 3)];
        }

        return [
            'token' => $token,
            'file' => $name,
            'rows' => count($table['rows']),
            'columns' => $columns,
            'tables' => array_map(fn ($t) => ['name' => $t, 'label' => Registry::tableLabel($t), 'targets' => $this->targets($t)], self::TABLES),
            'suggestion' => $this->suggest($table['columns'], $name),
        ];
    }

    /**
     * Step 2: import every row of an analysed file into $table, column by
     * column as $mapping says ([column => target], '' = skip). With
     * $rememberAs the matching is kept for the next file with these columns.
     *
     * @return array{stats: array{inserted: int, updated: int, unchanged: int, failed: int}, errors: string[], errors_total: int}
     *
     * @throws RecordException 404 file gone, 422 invalid matching
     */
    public function run(string $token, string $table, array $mapping, string $rememberAs = ''): array
    {
        $file = $this->staged($token);
        if (! in_array($table, self::TABLES, true)) {
            throw new RecordException([__('Choose what to import into.')]);
        }
        $targets = array_column($this->targets($table), null, 'key');
        $used = [];
        $columns = [];
        foreach ($file['columns'] as $i => $column) {
            $target = is_string($mapping[$column] ?? null) ? $mapping[$column] : '';
            if ($target === '') {
                continue;
            }
            if (! isset($targets[$target])) {
                throw new RecordException([__(':field: invalid value', ['field' => $column])]);
            }
            $slot = self::slot($target);
            if (isset($used[$slot])) {
                throw new RecordException([__('«:target» is matched to more than one column.', ['target' => $targets[$target]['label']])]);
            }
            $used[$slot] = true;
            $columns[$i] = $target;
        }
        if (! $columns) {
            throw new RecordException([__('Nothing is matched: choose which VetPal field each column fills.')]);
        }

        $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
        $errors = [];
        $total = 0;
        foreach ($file['rows'] as $n => $row) {
            $problems = [];
            $outcome = $this->importRow($table, $columns, $row, $problems);
            $stats[$outcome]++;
            if ($problems) {
                $total++;
                if (count($errors) < self::MAX_ERRORS) {
                    $errors[] = __('Line :line: :errors', ['line' => $n + 2, 'errors' => implode('; ', $problems)]);
                }
            }
        }
        if (trim($rememberAs) !== '') {
            $this->imports->saveMapping(mb_substr(trim($rememberAs), 0, 100), $table, $this->signature($file['columns']),
                array_filter(array_combine($file['columns'], array_map(fn ($i) => $columns[$i] ?? '', array_keys($file['columns'])))));
        }
        Storage::disk('local')->delete(self::STAGING."/$token.json");
        // One line in the activity log for the whole file [342], its rows
        // being none (RecordSaved::$bulk): which list, and how many came in.
        if ($stats['inserted'] + $stats['updated'] > 0) {
            Acted::dispatch('imported', $table, detail: '+'.$stats['inserted'].' / ~'.$stats['updated']);
        }

        return ['stats' => $stats, 'errors' => $errors, 'errors_total' => $total];
    }

    /** One row: 'inserted' | 'updated' | 'unchanged' | 'failed' (with $problems). */
    private function importRow(string $table, array $columns, array $row, array &$problems): string
    {
        $m = Registry::get($table);
        // First the names that tell namesakes apart: "Λούνα" of "Μαρία Παπαδοπούλου".
        $parents = [];
        foreach ($columns as $i => $target) {
            [$field, $how] = array_pad(explode(':', $target), 2, null);
            if ($how === 'with' && ($value = trim((string) ($row[$i] ?? ''))) !== '') {
                $parents[$field] = $value;
            }
        }
        $input = [];
        $byAlias = [];
        foreach ($columns as $i => $target) {
            $value = trim((string) ($row[$i] ?? ''));
            [$field, $how] = array_pad(explode(':', $target), 2, null);
            if ($value === '' || $how === 'with') {
                continue;
            }
            $f = $m['fields'][$field];
            if ($how === 'name') {
                if (isset($f['alias'])) {
                    $input[$f['alias']] = $value; // species / breed: Greek or English name, breed within its species
                    $byAlias[] = $field;

                    continue;
                }
                $ids = $this->imports->idsByName($f['ref'], $value, $parents[$field] ?? null);
                if (count($ids) !== 1) {
                    $problems[] = $this->notFound($table, $field, $value, $parents[$field] ?? null, (bool) $ids);

                    continue;
                }
                $value = $ids[0];
            } elseif (in_array($f['type'], ['date', 'datetime'], true)) {
                $value = self::isoDate($value, $f['type'] === 'datetime');
            }
            $input[$field] = $value;
        }
        if ($problems) {
            return 'failed';
        }

        $pk = $m['pk'];
        $id = (string) ($input[$pk] ?? '');
        try {
            if ($id !== '') {
                // Its own code: kept as the VetPal ID; an existing record is updated with what the file has —
                // unless that code is another record's (the old program numbered the same way VetPal does).
                $stored = $this->records->find($table, $id);
                if ($stored && ($clash = $this->clash($table, $stored, $input))) {
                    $problems[] = $clash;

                    return 'failed';
                }
            } else {
                // No code: the same record already in VetPal (imported before) is updated, not added again.
                $same = $this->sameRecords($table, $input);
                if (count($same) > 1) {
                    $problems[] = __('It matches several existing :table: add a code column to tell them apart.', ['table' => mb_strtolower(Registry::tableLabel($table))]);

                    return 'failed';
                }
                $id = $same[0] ?? '';
                $stored = $id !== '' ? $this->records->find($table, $id) : null;
            }
            if ($id === '') {
                [$data, $problems] = $this->service->normalize($table, [$pk => 'auto'] + $input);
                if ($problems) {
                    return 'failed';
                }
                unset($data[$pk]);
                $id = $this->records->insertWithNewId($table, $data);
                $outcome = 'inserted';
            } else {
                $merged = array_merge($stored ?? [], $input, [$pk => $id]);
                foreach ($byAlias as $field) {
                    unset($merged[$field]); // found by name instead
                }
                [$data, $problems] = $this->service->normalize($table, $merged, $stored ?? []);
                if ($problems) {
                    return 'failed';
                }
                $outcome = $this->records->upsert($table, $data);
            }
        } catch (QueryException $e) {
            $problems[] = DbErrors::message($e);

            return 'failed';
        }
        // One row of a file: stock still moves and occurrences are still made, but
        // nothing writes to an owner row by row (see App\Events\RecordSaved).
        RecordSaved::dispatch($table, $id, [], true, $outcome === 'inserted');

        return $outcome;
    }

    /** Why a linked record wasn't found by name: none, or several (then: name its owner, or use the code). */
    private function notFound(string $table, string $field, string $value, ?string $parent, bool $several): string
    {
        $ref = Registry::TABLES[$table]['fields'][$field]['ref'];
        $with = Registry::TABLES[$ref]['option_with'] ?? null;
        if (! $several) {
            return __("Unknown :field ':value'", ['field' => mb_strtolower(Registry::fieldLabel($table, $field)),
                'value' => $parent !== null ? "$value — $parent" : $value]);
        }
        if ($with !== null && $parent === null) {
            return __('«:value» matches more than one :table: add a column with the :parent or use the code', ['value' => $value,
                'table' => mb_strtolower(Registry::tableLabel($ref)), 'parent' => mb_strtolower(Registry::fieldLabel($ref, $with))]);
        }

        return __('«:value» matches more than one :table: use its code instead', ['value' => $parent !== null ? "$value — $parent" : $value,
            'table' => mb_strtolower(Registry::tableLabel($ref))]);
    }

    /**
     * A row with the code of a stored record: is it really that record? Not
     * when the file names it differently or puts it on another patient.
     */
    private function clash(string $table, array $stored, array $input): ?string
    {
        foreach (self::IDENTITY[$table] as $field) {
            if (! isset($input[$field]) || $stored[$field] === null) {
                continue;
            }
            $type = Registry::TABLES[$table]['fields'][$field]['type'];
            $same = $type === 'fk' ? (string) $input[$field] === (string) $stored[$field] : self::fold($input[$field]) === self::fold((string) $stored[$field]);
            if (! $same) {
                $display = Registry::TABLES[$table]['display'];

                return __('Code :code is already used in VetPal for «:name»: leave the code column out, or fix the code.', [
                    'code' => $stored[Registry::TABLES[$table]['pk']], 'name' => (string) $stored[$display]]);
            }
        }

        return null;
    }

    /**
     * Records already in VetPal that a row without a code describes (by the
     * fields in SAME_RECORD; owners also by phone, VAT number or email when
     * the file has one). Empty when the row lacks one of those fields.
     *
     * @return string[]
     */
    private function sameRecords(string $table, array $input): array
    {
        [$required, $optional] = self::SAME_RECORD[$table];
        $equal = [];
        foreach ($required as $field) {
            if (! isset($input[$field])) {
                return [];
            }
            $equal[$field] = $input[$field];
        }
        $anyOf = [];
        foreach ($optional as $field) {
            if (isset($input[$field])) {
                $type = Registry::TABLES[$table]['fields'][$field]['type'];
                $value = in_array($type, ['phone', 'vat'], true) ? preg_replace('/\D/', '', $input[$field]) : $input[$field];
                if ($table === 'owners') {
                    $anyOf[$field] = $value; // any one contact detail in common
                } else {
                    $equal[$field] = $value;
                }
            }
        }

        return $this->imports->idsWhere($table, $equal, $anyOf);
    }

    /**
     * What a column can fill in $table: each field, and for linked fields
     * also "by name"; [{key, label, required}]. The table's own code is
     * optional (new records get one), and so is a field that fills itself in
     * (an appointment's room: 'default_first') — it is still offered, since a
     * clinic with several rooms may well have the column, but a file without
     * one is not missing anything.
     */
    public function targets(string $table): array
    {
        $m = Registry::get($table);
        $out = [];
        foreach ($m['fields'] as $field => $f) {
            $label = Registry::fieldLabel($table, $field);
            $required = ! empty($f['required']) && empty($f['default_first']) && $field !== $m['pk'];
            if ($f['type'] === 'fk') {
                $out[] = ['key' => "$field:name", 'label' => __(':field (name)', ['field' => $label]), 'required' => $required];
                $out[] = ['key' => $field, 'label' => __(':field (code)', ['field' => $label]), 'required' => $required];
                if ($with = Registry::TABLES[$f['ref']]['option_with'] ?? null) {
                    // A patient's owner, to tell namesakes apart when the patient is given by name.
                    $out[] = ['key' => "$field:with", 'label' => __(':field (name)', ['field' => Registry::fieldLabel($f['ref'], $with)]), 'required' => false];
                }
            } else {
                $out[] = ['key' => $field, 'label' => $label, 'required' => $required];
            }
        }

        return $out;
    }

    /**
     * The best table and matching for these columns: a remembered one first,
     * else the table whose fields the column names match best, the file's
     * name ("clients.csv") counting too.
     *
     * @return array{table: string, mapping: array<string, string>, saved: ?string}
     */
    public function suggest(array $columns, string $fileName = ''): array
    {
        $saved = $this->imports->mappingsFor($this->signature($columns));
        if ($saved) {
            $table = (string) array_key_first($saved);

            return ['table' => $table, 'mapping' => array_intersect_key($saved[$table]['mapping'], array_flip($columns)), 'saved' => $saved[$table]['name']];
        }
        $best = ['table' => self::TABLES[0], 'mapping' => [], 'score' => -1];
        foreach (self::TABLES as $table) {
            [$mapping, $score] = $this->autoMatch($table, $columns);
            $score += $this->namedFor($table, $fileName) ? 5 : 0;
            if ($score > $best['score']) {
                $best = ['table' => $table, 'mapping' => $mapping, 'score' => $score];
            }
        }

        return ['table' => $best['table'], 'mapping' => $best['mapping'], 'saved' => null];
    }

    /** Does the file's name say it holds $table ("clients.csv", "VetPal - Ιδιοκτήτες.xlsx")? */
    private function namedFor(string $table, string $fileName): bool
    {
        $name = self::fold(pathinfo($fileName, PATHINFO_FILENAME));
        $words = self::FILE_NAMES[$table];
        $label = Registry::TABLES[$table]['label'];
        foreach (SetLocale::LOCALES as $locale) {
            $words[] = self::fold(Lang::has("table:$label", $locale) ? Lang::get("table:$label", [], $locale) : Lang::get($label, [], $locale));
        }

        return $name !== '' && (bool) array_filter($words, fn ($w) => preg_match('/(^| )'.preg_quote($w, '/').'( |$)/u', $name));
    }

    /**
     * An empty Excel file for $table: one column per field in the current
     * language (linked records by name, required ones marked *), choice
     * lists for fixed values. Its titles match back when it is imported.
     * With $example, a few made-up rows filled in (database/data/import_examples.php).
     *
     * @return array{name: string, spreadsheet: Spreadsheet}
     *
     * @throws RecordException 404 not importable
     */
    public function template(string $table, bool $example = false): array
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new RecordException([__('Choose what to import into.')], 404);
        }
        $fields = Registry::TABLES[$table]['fields'];
        // Linked records by name, what people have at hand; a visit or an appointment (named by its date) by code.
        [$book, $keys] = $this->sheet($table, array_filter($this->targets($table), function ($t) use ($fields) {
            [$field, $how] = array_pad(explode(':', $t['key']), 2, null);
            $byName = $how === 'name' || $how === 'with';

            return $fields[$field]['type'] !== 'fk' || $byName === (Registry::TABLES[$fields[$field]['ref']]['display'] === 'name');
        }));
        $sheet = $book->getActiveSheet();
        if (! $example) {
            return ['name' => 'VetPal - '.Registry::tableLabel($table).'.xlsx', 'spreadsheet' => $book];
        }
        foreach ($this->examples($table) as $r => $row) {
            foreach ($keys as $col => $key) {
                if (isset($row[$key])) {
                    // As text: phone numbers and ΑΦΜ keep their leading zeros, dates stay as written.
                    $sheet->getCell([$col, $r + 2])->setValueExplicit($this->exampleValue($table, $key, $row[$key]), DataType::TYPE_STRING);
                }
            }
        }

        return ['name' => 'VetPal - '.__(':table (example)', ['table' => Registry::tableLabel($table)]).'.xlsx', 'spreadsheet' => $book];
    }

    /**
     * A workbook with one sheet named after $table and a bold title row: one
     * column per target, in the current language (required ones marked *),
     * with a choice list under fixed values — titles that match back by
     * themselves on import. Also gives each column's target: [column number => key].
     *
     * @param  array<int, array{key: string, label: string, required: bool}>  $targets  from targets()
     * @return array{0: Spreadsheet, 1: array<int, string>}
     */
    public function sheet(string $table, array $targets): array
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], ' ', Registry::tableLabel($table)), 0, 31));
        $fields = Registry::TABLES[$table]['fields'];
        $keys = [];
        $col = 1;
        foreach ($targets as $t) {
            $field = explode(':', $t['key'])[0];
            $keys[$col] = $t['key'];
            $cell = $sheet->getCell([$col, 1]);
            $cell->setValue($t['label'].($t['required'] ? ' *' : ''));
            $cell->getStyle()->getFont()->setBold(true);
            $sheet->getColumnDimensionByColumn($col)->setWidth(max(14, mb_strlen($t['label']) + 4));
            if ($fields[$field]['type'] === 'enum') {
                $labels = array_map(fn ($code) => str_replace([',', '"'], ' ', Registry::enumLabel($fields[$field], (string) $code)), array_keys($fields[$field]['options']));
                $letter = Coordinate::stringFromColumnIndex($col);
                // Made, then set on its range: looking a range up with getDataValidation() fails once a sheet has two.
                $sheet->setDataValidation("{$letter}2:{$letter}".(ImportFile::MAX_ROWS + 1), (new DataValidation)
                    ->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setFormula1('"'.implode(',', $labels).'"'));
            }
            $col++;
        }
        $sheet->freezePane('A2');

        return [$book, $keys];
    }

    /** The example rows for $table: Greek for the Greek interface, else English. */
    private function examples(string $table): array
    {
        $all = require database_path('data/import_examples.php');

        return $all[App::getLocale() === 'el' ? 'el' : 'en'][$table] ?? [];
    }

    /** An example value as written in the file: a choice by its label, "{-30}" / "{+3 10:00}" as a date from today. */
    private function exampleValue(string $table, string $key, string $value): string
    {
        $f = Registry::TABLES[$table]['fields'][explode(':', $key)[0]];
        if ($f['type'] === 'enum') {
            return Registry::enumLabel($f, $value);
        }
        if (preg_match('/^\{([+-]\d+)(?: (\d\d:\d\d))?\}$/', $value, $m)) {
            $date = now()->addDays((int) $m[1]);

            return isset($m[2]) ? $date->format('Y-m-d').' '.$m[2] : $date->format('Y-m-d');
        }

        return $value;
    }

    /** [column => target] by name, each column and target used once; and how well it fits (required fields count double). */
    private function autoMatch(string $table, array $columns): array
    {
        $names = [];
        foreach ($this->targets($table) as $t) {
            [$field, $how] = array_pad(explode(':', $t['key']), 2, null);
            $words = [...(self::SYNONYMS['*'][$t['key']] ?? []), ...(self::SYNONYMS[$table][$t['key']] ?? [])];
            // A linked field's own label («Ιδιοκτήτης») usually heads a column of names: it suggests "by name".
            $fk = Registry::TABLES[$table]['fields'][$field]['type'] === 'fk';
            if ($how === 'name' || ($how === null && ! $fk)) {
                foreach (SetLocale::LOCALES as $locale) {
                    $words[] = Lang::get(Registry::TABLES[$table]['fields'][$field]['label'] ?? ucwords(str_replace('_', ' ', preg_replace('/_id$/', '', $field))), [], $locale);
                }
            }
            if ($how === null) {
                $words[] = $field;
            }
            array_push($words, ...($this->labelsEverywhere($table)[$t['key']] ?? [])); // the template's titles
            $names[$t['key']] = ['words' => array_unique(array_map([self::class, 'fold'], $words)), 'required' => $t['required']];
        }
        $candidates = [];
        foreach ($columns as $column) {
            $c = self::fold($column);
            foreach ($names as $key => $n) {
                if (in_array($c, $n['words'], true)) {
                    $candidates[] = [$column, $key, 3 + ($n['required'] ? 1 : 0)];
                } elseif (array_filter($n['words'], fn ($w) => strlen($w) > 3 && preg_match('/(^| )'.preg_quote($w, '/').'( |$)/u', $c))) {
                    $candidates[] = [$column, $key, 1 + ($n['required'] ? 1 : 0)];
                }
            }
        }
        usort($candidates, fn ($a, $b) => $b[2] <=> $a[2]);
        $mapping = [];
        $taken = [];
        $score = 0;
        foreach ($candidates as [$column, $key, $points]) {
            $slot = self::slot($key);
            if (isset($mapping[$column]) || isset($taken[$slot])) {
                continue;
            }
            $mapping[$column] = $key;
            $taken[$slot] = true;
            $score += $points;
        }

        return [$mapping, $score];
    }

    /** @var array<string, array<string, string[]>> */
    private array $labels = [];

    /** [target => its label in each language], as the template titles them. */
    private function labelsEverywhere(string $table): array
    {
        if (! isset($this->labels[$table])) {
            $current = App::getLocale();
            foreach (SetLocale::LOCALES as $locale) {
                App::setLocale($locale);
                foreach ($this->targets($table) as $t) {
                    $this->labels[$table][$t['key']][] = $t['label'];
                }
            }
            App::setLocale($current);
        }

        return $this->labels[$table];
    }

    /** A date as written in other programs (2026-10-21, 21/10/2026, 21.10.26 [10:30]) as Y-m-d [H:i]; else as given. */
    public static function isoDate(string $value, bool $withTime): string
    {
        $v = trim($value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{2}))?/', $v, $m)) {
            [$y, $mo, $d, $h, $i] = [(int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? null, $m[5] ?? null];
        } elseif (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})(?:[ ,T]+(\d{1,2})[:.](\d{2})(?:[:.]\d{2})?)?$/', $v, $m)) {
            [$d, $mo, $y, $h, $i] = [(int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? null, $m[5] ?? null];
            if ($y < 100) {
                $y += $y <= (int) date('y') + 1 ? 2000 : 1900;
            }
        } else {
            return $value;
        }
        if (! checkdate($mo, $d, $y)) {
            return $value;
        }
        $date = sprintf('%04d-%02d-%02d', $y, $mo, $d);

        return $withTime ? $date.' '.($h !== null && $h !== '' ? sprintf('%02d:%02d', (int) $h, (int) $i) : '00:00') : $date;
    }

    /** Lower case, no accents (Greek or Latin), dots dropped («Α.Φ.Μ.» → αφμ), other punctuation as single spaces. */
    public static function fold(string $s): string
    {
        $s = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($s, \Normalizer::FORM_D) : $s;
        $s = mb_strtolower(preg_replace('/\p{Mn}/u', '', $s) ?? $s);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', str_replace(['ς', '.'], ['σ', ''], $s)) ?? $s);
    }

    /** What a column fills: its field (by code or by name, one or the other), or the patient's owner beside it. */
    private static function slot(string $target): string
    {
        return str_ends_with($target, ':with') ? $target : explode(':', $target)[0];
    }

    private function signature(array $columns): string
    {
        return sha1(implode("\x1f", array_map([self::class, 'fold'], $columns)));
    }

    /** @throws RecordException 404 unknown or expired */
    private function staged(string $token): array
    {
        $path = self::STAGING."/$token.json";
        if (! preg_match('/^[0-9a-f-]{36}$/', $token) || ! Storage::disk('local')->exists($path)) {
            throw new RecordException([__('The uploaded file has expired: upload it again.')], 404);
        }

        $file = json_decode((string) Storage::disk('local')->get($path), true);
        if (($file['user'] ?? null) !== Tenant::id()) {
            throw new RecordException([__('The uploaded file has expired: upload it again.')], 404); // someone else's upload
        }

        return $file;
    }

    /** Uploaded files not imported within the hour are dropped. */
    private function forgetOldFiles(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::STAGING) as $old) {
            if ($disk->lastModified($old) < time() - self::STAGING_HOURS * 3600) {
                $disk->delete($old);
            }
        }
    }
}
