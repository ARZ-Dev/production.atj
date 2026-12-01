<?php

namespace Database\Seeders;

use App\Models\Capacity;
use App\Models\Preparation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Item type, item and unit ids are the parent's (erp_auth), as a fresh
 * auth-service seed assigns them — this app can't read the parent's database
 * on the server, so they're written out; keep them in step with
 * auth-service's item seeders. Each list is code => [item id, basic unit id,
 * item type id (the item's own), basic units per unit of the machine's rate].
 */
class CapacitySeeder extends Seeder
{
    /** What Mixing makes — every SFG Massa Tomate item, rated in KG, its basic unit. */
    private const SFG_MASSA_TOMATE = [
        '402000003' => [119, 147, 12, 1], // Tomato Paste Bulk Brix 22-24
        'MTTP'      => [120, 148, 12, 1], // Mama Tia Tomato Paste
        'SFGMT-01'  => [122, 150, 12, 1], // Mamatia
        'SFGMT-02'  => [123, 151, 12, 1], // Dourado
        'SFGMT-03'  => [124, 152, 12, 1], // Yokabel
        'SFGMT-04'  => [125, 153, 12, 1], // Super Chef
        'SFGMT-05'  => [126, 154, 12, 1], // Adal
        'SFGMT-06'  => [127, 155, 12, 1], // Cereal
        'SFGMT-07'  => [128, 156, 12, 1], // Apple
        'SFGMT-08'  => [129, 157, 12, 1], // Kup Dourado
        'SFGMT-09'  => [130, 158, 12, 1], // Sauce of Peeled Tomato
    ];

    /**
     * The Bolacha mixers' preparations (PreparationSeeder) => the station of
     * the same name (StationSeeder). Each preparation takes its station's
     * rate on every SFG Bolacha item (BolachaRecipeSeeder::PRODUCTS, all KG,
     * their basic unit), as Mixing does on every SFG Massa Tomate one — the
     * factory's figures of 2026-12-01. A station without a rate would leave
     * its preparation without capacities, so its mixes would take
     * LineRunService::MIX_DEFAULT_MINUTES.
     */
    private const BOLACHA_MIXERS = [
        2 => 39, 3 => 40, 4 => 41, 5 => 42, 6 => 43, 7 => 44, 8 => 45, 9 => 46, // Mixer ZM 500 1–8
        10 => 47, 11 => 48,                                                     // Mixer ZM 1100 1, 2
        13 => 71, 14 => 73,                                                     // Wafer Dough / Cream Mixer
    ];

    private const SFG_BOLACHA_TYPE_ID = 16;

    /**
     * Run the database seeds. Runs after PreparationSeeder.
     *
     * Only preparations have capacities: a line's speed comes from its
     * stations (StationSeeder) and packagings are gone (2026-10-29). A
     * preparation keeps one capacity per item, in its basic unit (the unit is
     * the one it was entered in), per hour. Every preparation listed ends up
     * with exactly these — matched on those keys and updated in place,
     * anything else on it removed (all of it, for a mixer whose station has
     * no rate), as saving its capacity page does; preparations not listed
     * are left alone. The mixers' rates are read from StationSeeder's
     * constants, not from the stations table.
     */
    public function run(): void
    {
        // "Equipment and capacity Massa tomate.xlsx" (sheet FAB MASSA TOMAT).
        $placeables = [1 => $this->rates(Preparation::class, 1, self::SFG_MASSA_TOMATE, 3500)]; // Mixing — 3.5 t/h

        // The Bolacha mixers, at their stations' rates.
        $sfgBolacha = array_map(fn(array $product) => [$product[0], $product[1], self::SFG_BOLACHA_TYPE_ID, 1], BolachaRecipeSeeder::PRODUCTS);

        foreach (self::BOLACHA_MIXERS as $preparationId => $stationId) {
            [, , , $rate, $per] = StationSeeder::STATIONS[$stationId];

            $placeables[$preparationId] = $rate === null
                ? []
                : $this->rates(Preparation::class, $preparationId, $sfgBolacha, $rate * ($per === 'minute' ? 60 : 1));
        }

        DB::transaction(function () use ($placeables) {
            foreach ($placeables as $preparationId => $rows) {
                Capacity::where('capacityable_type', Preparation::class)
                    ->where('capacityable_id', $preparationId)
                    ->whereNotIn('item_id', array_column($rows, 'item_id'))
                    ->delete();

                foreach ($rows as $row) {
                    Capacity::updateOrCreate(
                        ['capacityable_type' => $row['model'], 'capacityable_id' => $row['id'], 'item_id' => $row['item_id']],
                        ['item_type_id' => $row['item_type_id'], 'item_unit_id' => $row['item_unit_id'], 'capacity' => $row['capacity']]
                    );
                }
            }
        });
    }

    /**
     * A machine's rate per hour on each of its items, converted to the
     * item's basic unit.
     */
    private function rates(string $model, int $id, array $items, float $perHour): array
    {
        return array_map(fn(array $item) => [
            'model' => $model,
            'id' => $id,
            'item_id' => $item[0],
            'item_unit_id' => $item[1],
            'item_type_id' => $item[2],
            'capacity' => round($perHour * $item[3], 2),
        ], array_values($items));
    }
}
