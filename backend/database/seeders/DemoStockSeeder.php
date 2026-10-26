<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Database\Seeder;

/**
 * Demo materials: vaccines, medicines, controlled drugs, consumables and food,
 * their batches, and what the existing visits used (matched to each visit's
 * diagnosis and treatment). Everything goes through RecordService, as in the
 * app, so batches and uses move the stock and expired lots are refused. The
 * result shows every dashboard alert: low stock, lots expiring soon and an
 * expired lot with stock left.
 *
 *   php artisan db:seed --class=DemoStockSeeder
 *
 * Only runs while there are no materials yet.
 */
class DemoStockSeeder extends Seeder
{
    /** key => [name, category, unit, min stock, stock (materials without batches)] */
    private const PRODUCTS = [
        'rabies' => ['Εμβόλιο λύσσας', 'vaccine', 'δόσεις', 10, 0],
        'dhppi' => ['Εμβόλιο DHPPi σκύλου', 'vaccine', 'δόσεις', 8, 0],
        'rcp' => ['Εμβόλιο γάτας RCP (τριπλό)', 'vaccine', 'δόσεις', 6, 0],
        'rhd' => ['Εμβόλιο κουνελιού RHD/μυξωμάτωσης', 'vaccine', 'δόσεις', 2, 0],
        'ketamine' => ['Κεταμίνη 100 mg/ml', 'controlled', 'ml', 20, 0],
        'butorphanol' => ['Βουτορφανόλη 10 mg/ml', 'controlled', 'ml', 5, 0],
        'propofol' => ['Προποφόλη 10 mg/ml', 'medicine', 'ml', 40, 0],
        'meloxicam' => ['Μελοξικάμη 5 mg/ml ενέσιμη', 'medicine', 'ml', 10, 0],
        'amoxiclav' => ['Αμοξικιλλίνη/κλαβουλανικό 250 mg', 'medicine', 'δισκία', 30, 0],
        'ear' => ['Ωτικές σταγόνες', 'medicine', 'φιαλίδια', 5, 0],
        'eye' => ['Οφθαλμικές σταγόνες', 'medicine', 'φιαλίδια', 5, 0],
        'spoton' => ['Αντιπαρασιτικό spot-on', 'medicine', 'πιπέτες', 12, 0],
        'ringer' => ['Ορός Ringer Lactate 500 ml', 'consumable', 'σάκοι', 10, 14],
        'syringes' => ['Σύριγγες 5 ml', 'consumable', 'τεμάχια', 100, 80],
        'gauze' => ['Γάζες αποστειρωμένες', 'consumable', 'πακέτα', 20, 45],
        'sutures' => ['Ράμματα απορροφήσιμα 3-0', 'consumable', 'τεμάχια', 10, 12],
        'chlorhexidine' => ['Χλωρεξιδίνη 4%', 'consumable', 'φιάλες', 2, 3],
        'food' => ['Τροφή γαστρεντερική 400 g', 'food', 'κονσέρβες', 12, 18],
    ];

    /** [material, lot number, received, expiry date, quantity received] */
    private const BATCHES = [
        ['rabies', 'RB2401', '2026-03-01', '2026-11-30', 20],    // expiring soon
        ['rabies', 'RB2507', '2026-09-15', '2027-08-31', 25],
        ['dhppi', 'DH5521', '2026-04-01', '2027-04-30', 15],
        ['rcp', 'FC3310', '2026-04-10', '2026-12-15', 6],        // runs low
        ['rhd', 'RH0098', '2026-02-01', '2026-10-10', 4],        // expired, 2 left
        ['ketamine', 'KT7781', '2026-03-01', '2027-06-30', 50],
        ['ketamine', 'KT8020', '2026-10-02', '2028-01-31', 20],
        ['butorphanol', 'BT1102', '2026-06-01', '2027-02-28', 10],
        ['propofol', 'PF4410', '2026-07-01', '2026-12-05', 100], // expiring soon
        ['meloxicam', 'MX2201', '2026-03-01', '2027-03-31', 30],
        ['amoxiclav', 'AC9001', '2026-08-01', '2027-09-30', 100],
        ['ear', 'OT3305', '2026-03-01', '2026-12-20', 8],
        ['eye', 'OP7712', '2026-03-01', '2027-05-31', 10],
        ['spoton', 'SP6650', '2025-10-01', '2027-01-31', 24],
    ];

    /** Visit => [[material, lot (or null), quantity], …] */
    private const USES = [
        'H031' => [['spoton', 'SP6650', 1]],                                                // fleas
        'H023' => [['spoton', 'SP6650', 1]],
        'H025' => [['spoton', 'SP6650', 2]],
        'H030' => [['ketamine', 'KT7781', 1], ['meloxicam', 'MX2201', 1], ['sutures', null, 2], // cat spay
            ['gauze', null, 2], ['syringes', null, 3], ['chlorhexidine', null, 1]],
        'H022' => [['eye', 'OP7712', 1]],                                                   // conjunctivitis
        'H026' => [['rabies', 'RB2401', 1], ['dhppi', 'DH5521', 1]],                        // dog check-up + vaccines
        'H033' => [['rabies', 'RB2401', 1], ['dhppi', 'DH5521', 1]],                        // annual vaccine
        'H027' => [['eye', 'OP7712', 1]],
        'H020' => [['ringer', null, 2], ['food', null, 6], ['syringes', null, 2]],           // gastroenteritis
        'H024' => [['ketamine', 'KT7781', 1], ['butorphanol', 'BT1102', 1], ['propofol', 'PF4410', 2], // spay
            ['sutures', null, 1], ['gauze', null, 1], ['syringes', null, 2]],
        'H018' => [['rhd', 'RH0098', 1]],                                                   // rabbit vaccine
        'H017' => [['meloxicam', 'MX2201', 1], ['syringes', null, 1]],                      // sprain
        'H016' => [['eye', 'OP7712', 1]],
        'H015' => [['eye', 'OP7712', 1]],
        'H014' => [['rcp', 'FC3310', 1]],                                                   // cat check-up + vaccine
        'H012' => [['ringer', null, 1], ['food', null, 4]],
        'H011' => [['rcp', 'FC3310', 1]],
        'H010' => [['rhd', 'RH0098', 1]],
        'H009' => [['rabies', 'RB2401', 1], ['dhppi', 'DH5521', 1]],
        'H007' => [['rabies', 'RB2507', 1]],
        'H006' => [['ear', 'OT3305', 1]],                                                   // otitis
        'H005' => [['ear', 'OT3305', 1]],
        'H004' => [['ketamine', 'KT8020', 1], ['butorphanol', 'BT1102', 1], ['propofol', 'PF4410', 3], // dental under anaesthesia
            ['amoxiclav', 'AC9001', 10], ['gauze', null, 1], ['syringes', null, 2]],
        'H002' => [['rcp', 'FC3310', 1]],
    ];

    /** For the first user (the demo clinic). */
    public function run(RecordService $records): void
    {
        Tenant::act((int) User::query()->min('id'), fn () => $this->seed($records));
    }

    private function seed(RecordService $records): void
    {
        if (Tenant::table('products')->exists()) {
            $this->command->warn('Materials already exist: demo data not added.');

            return;
        }
        $products = [];
        foreach (self::PRODUCTS as $key => [$name, $category, $unit, $min, $stock]) {
            $products[$key] = $records->create('products', ['name' => $name, 'category' => $category, 'unit' => $unit,
                'min_stock' => $min, 'stock' => $stock])['id'];
        }
        $lots = [];
        foreach (self::BATCHES as [$key, $lot, $received, $expiry, $quantity]) {
            $lots[$lot] = $records->create('stock_batches', ['product_id' => $products[$key], 'lot_number' => $lot,
                'received_date' => $received, 'expiry_date' => $expiry, 'received_quantity' => $quantity])['id'];
        }
        $uses = 0;
        foreach (self::USES as $visit => $rows) {
            if (! Tenant::table('clinical_history')->where('record_id', $visit)->exists()) {
                continue; // a database without that demo visit
            }
            foreach ($rows as [$key, $lot, $quantity]) {
                $records->create('stock_usage', ['record_id' => $visit, 'product_id' => $products[$key],
                    'batch_id' => $lot ? $lots[$lot] : null, 'quantity' => $quantity]);
                $uses++;
            }
        }
        $this->command->info(count($products).' materials, '.count($lots)." batches, $uses uses added.");
    }
}
