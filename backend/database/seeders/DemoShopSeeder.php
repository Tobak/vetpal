<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\RecordService;
use App\Support\Tenant;
use Illuminate\Database\Seeder;

/**
 * What the demo clinic sells in the owners' portal (App\Services\ProductOrderService):
 * food, a few consumables and the odd accessory, priced and marked «Owners
 * can order it» — and the gastrointestinal food DemoStockSeeder already put on
 * the shelf, put on sale beside them.
 *
 *   php artisan db:seed --class=DemoShopSeeder
 *
 * A **top-up**, unlike DemoStockSeeder (which runs only while there are no
 * materials, so it can never add these to a clinic that has some): a material
 * is looked for by its name and written only where it is missing, and one
 * already on sale is left as the clinic has it. Everything goes through
 * RecordService, so the rule that keeps prescription medicines out of the
 * portal is asked of every row here too.
 *
 * Two are out of stock on purpose: the portal then says «the clinic will get
 * it in for you», which is the other half of what an owner can be told.
 */
class DemoShopSeeder extends Seeder
{
    /** [name, category, unit, price (VAT included), in stock, minimum stock] */
    public const PRODUCTS = [
        ['Ξηρά τροφή σκύλου ενήλικου 12 kg', 'food', 'σακιά', '38.90', 6, 2],
        ['Ξηρά τροφή γάτας ενήλικης 2 kg', 'food', 'σακιά', '17.50', 10, 3],
        ['Νεφρική δίαιτα γάτας 85 g', 'food', 'φακελάκια', '1.60', 48, 12],
        ['Υποαλλεργική τροφή σκύλου 2 kg', 'food', 'σακιά', '29.90', 0, 2],
        ['Λιχουδιές οδοντικής φροντίδας', 'food', 'συσκευασίες', '6.80', 15, 4],
        ['Σαμπουάν για ευαίσθητο δέρμα 250 ml', 'consumable', 'φιάλες', '12.50', 8, 2],
        ['Οδοντόβουρτσα και οδοντόκρεμα', 'consumable', 'σετ', '8.50', 6, 2],
        ['Ελισαβετιανό κολάρο (M)', 'consumable', 'τεμάχια', '7.00', 12, 3],
        ['Λουρί περιπάτου', 'other', 'τεμάχια', '14.90', 4, 1],
        ['Άμμος γάτας 10 l', 'other', 'σακιά', '9.90', 0, 2],
    ];

    /** DemoStockSeeder's own food, and what it is sold at. */
    private const ALREADY_ON_THE_SHELF = ['Τροφή γαστρεντερική 400 g', '2.60'];

    /** For the first user (the demo clinic). */
    public function run(RecordService $records): void
    {
        Tenant::act((int) User::query()->min('id'), fn () => $this->seed($records));
    }

    private function seed(RecordService $records): void
    {
        $added = 0;
        foreach (self::PRODUCTS as [$name, $category, $unit, $price, $stock, $min]) {
            if (Tenant::table('products')->where('name', $name)->exists()) {
                continue;
            }
            $records->create('products', ['name' => $name, 'category' => $category, 'unit' => $unit,
                'stock' => $stock, 'min_stock' => $min, 'portal' => 'yes', 'price' => $price, 'vat_rate' => 24]);
            $added++;
        }

        [$name, $price] = self::ALREADY_ON_THE_SHELF;
        $row = Tenant::table('products')->where('name', $name)->where('portal', 'no')->first();
        $food = $row?->product_id;
        if ($row !== null) {
            // The whole row, as the card sends it, with the sale on top.
            $records->update('products', (string) $food, ['portal' => 'yes', 'price' => $price, 'vat_rate' => 24] + (array) $row);
        }

        $this->command->info("$added materials put on sale in the portal".($food !== null ? ", and «{$name}» beside them." : '.'));
    }
}
