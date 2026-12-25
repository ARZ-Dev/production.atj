<?php

namespace App\Services;

/**
 * Talks to the parent project's warehouse-inventory API. The inventory itself
 * lives in the parent DB; this project only reads it and pushes operations.
 */
class InventoryService
{
    public function __construct(private ApiService $api)
    {
    }

    // ─── Reads ───────────────────────────────────────────────

    /** All live inventory rows for a warehouse. */
    public function forWarehouse($warehouseId): array
    {
        return $this->api->get('/v1/warehouse-inventories', [
            'warehouse_id' => $warehouseId,
        ])['data'] ?? [];
    }

    /** A single inventory row (quantity + pendings); zeroed structure when none. */
    public function find($warehouseId, $itemId, $itemUnitId): array
    {
        return $this->api->get('/v1/warehouse-inventories/find', [
            'warehouse_id' => $warehouseId,
            'item_id'      => $itemId,
            'item_unit_id' => $itemUnitId,
        ])['data'] ?? [];
    }

    /**
     * What can still be claimed for one item/unit: on hand, minus what is
     * already reserved out or held in process.
     *
     * Null means the read itself failed — the API layer turns an unreachable
     * parent into an empty payload, which is otherwise indistinguishable from
     * a warehouse that simply has no row for the item (a genuine 0).
     */
    public function available($warehouseId, $itemId, $itemUnitId): ?float
    {
        $response = $this->api->get('/v1/warehouse-inventories/find', [
            'warehouse_id' => $warehouseId,
            'item_id'      => $itemId,
            'item_unit_id' => $itemUnitId,
        ]);

        if (!($response['success'] ?? false)) {
            return null;
        }

        $row = $response['data'] ?? [];

        return (float) ($row['quantity'] ?? 0)
            - (float) ($row['quantity_pending_out'] ?? 0)
            - (float) ($row['quantity_in_process'] ?? 0);
    }

    /**
     * available() for several items of one warehouse — from the warehouse's
     * whole stock in one call rather than a call per item. As there, null means
     * the read failed and an item without a row is a genuine 0.
     *
     * @param  array  $pairs  [[item id, item unit id], …]
     * @return array<string, float|null>  "item id:item unit id" => available
     */
    public function availableMany($warehouseId, array $pairs): array
    {
        $keyed = [];
        foreach ($pairs as [$itemId, $itemUnitId]) {
            $keyed["{$itemId}:{$itemUnitId}"] = [$itemId, $itemUnitId];
        }

        // For one or two, asking for just those is the smaller read.
        if (count($keyed) < 3) {
            return array_map(fn(array $pair) => $this->available($warehouseId, ...$pair), $keyed);
        }

        $response = $this->api->get('/v1/warehouse-inventories', ['warehouse_id' => $warehouseId]);

        if (!($response['success'] ?? false)) {
            return array_map(fn() => null, $keyed);
        }

        $rows = collect($response['data'] ?? [])
            ->sortByDesc('id')
            ->keyBy(fn(array $row) => "{$row['item_id']}:{$row['item_unit_id']}");

        return array_map(function (array $pair) use ($rows) {
            $row = $rows["{$pair[0]}:{$pair[1]}"] ?? [];

            return (float) ($row['quantity'] ?? 0)
                - (float) ($row['quantity_pending_out'] ?? 0)
                - (float) ($row['quantity_in_process'] ?? 0);
        }, $keyed);
    }

    // ─── Writes ──────────────────────────────────────────────

    /** Apply a batch of operations atomically. Returns the raw API response. */
    public function apply(array $operations): array
    {
        return $this->api->post('/v1/warehouse-inventories/apply', [
            'operations' => array_values($operations),
        ]);
    }

    /**
     * Apply a batch and throw on failure (e.g. insufficient stock) so the caller's
     * surrounding try/catch can roll back its local transaction and surface the message.
     */
    public function applyOrFail(array $operations): void
    {
        if (empty($operations)) {
            return;
        }

        $response = $this->apply($operations);

        if (!($response['success'] ?? false)) {
            throw new \RuntimeException($response['message'] ?? 'Inventory update failed.');
        }
    }

    // ─── Operation builders ──────────────────────────────────

    public static function reserveIn($warehouseId, $itemId, $itemUnitId, $quantity): array
    {
        return self::line('reserve_in', $warehouseId, $itemId, $itemUnitId, ['quantity' => (float) $quantity]);
    }

    public static function reserveOut($warehouseId, $itemId, $itemUnitId, $quantity): array
    {
        return self::line('reserve_out', $warehouseId, $itemId, $itemUnitId, ['quantity' => (float) $quantity]);
    }

    public static function releaseIn($warehouseId, $itemId, $itemUnitId, $quantity): array
    {
        return self::line('release_in', $warehouseId, $itemId, $itemUnitId, ['quantity' => (float) $quantity]);
    }

    public static function releaseOut($warehouseId, $itemId, $itemUnitId, $quantity): array
    {
        return self::line('release_out', $warehouseId, $itemId, $itemUnitId, ['quantity' => (float) $quantity]);
    }

    public static function confirmIn($warehouseId, $itemId, $itemUnitId, $pendingQuantity, $actualQuantity): array
    {
        return self::line('confirm_in', $warehouseId, $itemId, $itemUnitId, [
            'pending_quantity' => (float) $pendingQuantity,
            'actual_quantity'  => (float) $actualQuantity,
        ]);
    }

    public static function confirmOut($warehouseId, $itemId, $itemUnitId, $pendingQuantity, $actualQuantity): array
    {
        return self::line('confirm_out', $warehouseId, $itemId, $itemUnitId, [
            'pending_quantity' => (float) $pendingQuantity,
            'actual_quantity'  => (float) $actualQuantity,
        ]);
    }

    // ─── "In process" holds (production events) ──────────────
    //
    // Events tie stock up in quantity_in_process rather than the pending
    // columns, which stay reserved for stock-outs and wastes only.

    public static function reserveProcess($warehouseId, $itemId, $itemUnitId, $quantity): array
    {
        return self::line('reserve_process', $warehouseId, $itemId, $itemUnitId, ['quantity' => (float) $quantity]);
    }

    public static function releaseProcess($warehouseId, $itemId, $itemUnitId, $quantity): array
    {
        return self::line('release_process', $warehouseId, $itemId, $itemUnitId, ['quantity' => (float) $quantity]);
    }

    public static function confirmProcessIn($warehouseId, $itemId, $itemUnitId, $pendingQuantity, $actualQuantity): array
    {
        return self::line('confirm_process_in', $warehouseId, $itemId, $itemUnitId, [
            'pending_quantity' => (float) $pendingQuantity,
            'actual_quantity'  => (float) $actualQuantity,
        ]);
    }

    public static function confirmProcessOut($warehouseId, $itemId, $itemUnitId, $pendingQuantity, $actualQuantity): array
    {
        return self::line('confirm_process_out', $warehouseId, $itemId, $itemUnitId, [
            'pending_quantity' => (float) $pendingQuantity,
            'actual_quantity'  => (float) $actualQuantity,
        ]);
    }

    protected static function line(string $op, $warehouseId, $itemId, $itemUnitId, array $extra): array
    {
        return array_merge([
            'op'           => $op,
            'warehouse_id' => (int) $warehouseId,
            'item_id'      => (int) $itemId,
            'item_unit_id' => (int) $itemUnitId,
        ], $extra);
    }
}
