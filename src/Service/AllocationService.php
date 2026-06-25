<?php

namespace App\Service;

use App\Repository\WarehouseStockRepository;

class AllocationService
{
    public function __construct(
        private readonly WarehouseStockRepository $warehouseStockRepository,
        private readonly HaversineService $haversineService,
    ) {}

    /**
     * Returns ['allocation' => [...], 'missing' => [...]]
     * allocation: [['warehouseId' => int, 'productId' => int, 'quantity' => int], ...]
     * missing: [['productId' => int, 'requested' => int, 'available' => int], ...]
     */
    public function allocate(array $items, float $deliveryLat, float $deliveryLon): array
    {
        $stockMap = $this->buildStockMap($items);

        $fulfilableItems = [];
        $missing = [];

        foreach ($items as $item) {
            $totalAvailable = array_sum($stockMap[$item['productId']] ?? []);
            if ($totalAvailable < $item['quantity']) {
                $missing[] = [
                    'productId' => $item['productId'],
                    'requested' => $item['quantity'],
                    'available' => $totalAvailable,
                ];
            } else {
                $fulfilableItems[] = $item;
            }
        }

        if (empty($fulfilableItems)) {
            return ['allocation' => [], 'missing' => $missing];
        }

        $warehouseIds = $this->getRelevantWarehouseIds($stockMap);
        $warehouses = $this->warehouseStockRepository->getWarehouseCoordinates($warehouseIds);

        for ($size = 1; $size <= count($warehouseIds); $size++) {
            $combinations = $this->getCombinations($warehouseIds, $size);
            $bestAllocation = null;
            $bestDistance = PHP_FLOAT_MAX;

            foreach ($combinations as $combo) {
                $allocation = $this->tryAllocate($fulfilableItems, $combo, $stockMap);
                if ($allocation === null) {
                    continue;
                }

                $distance = $this->totalDistance($combo, $warehouses, $deliveryLat, $deliveryLon);
                $leftover = $this->totalLeftover($allocation, $stockMap);
                $bestLeftoverData = $this->bestLeftover($bestAllocation, $stockMap);

                if (
                    $distance < $bestDistance ||
                    (
                        $distance === $bestDistance &&
                        (
                            $leftover['fullyEmptied'] > $bestLeftoverData['fullyEmptied'] ||
                            (
                                $leftover['fullyEmptied'] === $bestLeftoverData['fullyEmptied'] &&
                                $leftover['totalLeftover'] < $bestLeftoverData['totalLeftover']
                            )
                        )
                    )
                ) {
                    $bestDistance = $distance;
                    $bestAllocation = $allocation;
                }
            }

            if ($bestAllocation !== null) {
                return ['allocation' => $bestAllocation, 'missing' => $missing];
            }
        }

        return ['allocation' => [], 'missing' => $missing];
    }

    private function buildStockMap(array $items): array
    {
        $productIds = array_column($items, 'productId');
        $stocks = $this->warehouseStockRepository->findByProductIds($productIds);

        $map = [];
        foreach ($stocks as $stock) {
            $map[$stock['productId']][$stock['warehouseId']] = $stock['quantity'];
        }

        return $map;
    }

    private function getRelevantWarehouseIds(array $stockMap): array
    {
        $ids = [];
        foreach ($stockMap as $warehouseStocks) {
            foreach (array_keys($warehouseStocks) as $warehouseId) {
                $ids[$warehouseId] = true;
            }
        }

        return array_keys($ids);
    }

    private function tryAllocate(array $items, array $warehouseIds, array $stockMap): ?array
    {
        $allocation = [];
        $usedStock = [];

        foreach ($items as $item) {
            $remaining = $item['quantity'];

            $available = [];
            foreach ($warehouseIds as $wId) {
                $qty = ($stockMap[$item['productId']][$wId] ?? 0) - ($usedStock[$wId][$item['productId']] ?? 0);
                if ($qty > 0) {
                    $available[$wId] = $qty;
                }
            }
            arsort($available);

            foreach ($available as $wId => $qty) {
                $take = min($remaining, $qty);
                $allocation[] = [
                    'warehouseId' => $wId,
                    'productId' => $item['productId'],
                    'quantity' => $take,
                ];
                $usedStock[$wId][$item['productId']] = ($usedStock[$wId][$item['productId']] ?? 0) + $take;
                $remaining -= $take;

                if ($remaining === 0) {
                    break;
                }
            }

            if ($remaining > 0) {
                return null;
            }
        }

        return $allocation;
    }

    private function getCombinations(array $items, int $size): array
    {
        if ($size === 1) {
            return array_map(fn($item) => [$item], $items);
        }

        $combinations = [];
        $count = count($items);

        for ($i = 0; $i <= $count - $size; $i++) {
            $rest = $this->getCombinations(array_slice($items, $i + 1), $size - 1);
            foreach ($rest as $combination) {
                $combinations[] = array_merge([$items[$i]], $combination);
            }
        }

        return $combinations;
    }

    private function totalDistance(array $warehouseIds, array $warehouses, float $lat, float $lon): float
    {
        $total = 0;
        foreach ($warehouseIds as $id) {
            if (isset($warehouses[$id])) {
                $total += $this->haversineService->calculate(
                    $warehouses[$id]['latitude'],
                    $warehouses[$id]['longitude'],
                    $lat,
                    $lon
                );
            }
        }

        return $total;
    }

    private function totalLeftover(array $allocation, array $stockMap): array
    {
        $used = [];
        foreach ($allocation as $a) {
            $used[$a['warehouseId']][$a['productId']] = ($used[$a['warehouseId']][$a['productId']] ?? 0) + $a['quantity'];
        }

        $fullyEmptied = 0;
        $totalLeftover = 0;

        foreach ($used as $wId => $products) {
            foreach ($products as $pId => $qty) {
                $remaining = ($stockMap[$pId][$wId] ?? 0) - $qty;
                $totalLeftover += $remaining;
                if ($remaining === 0) {
                    $fullyEmptied++;
                }
            }
        }

        return [
            'fullyEmptied' => $fullyEmptied,
            'totalLeftover' => $totalLeftover,
        ];
    }

    private function bestLeftover(?array $allocation, array $stockMap): array
    {
        if ($allocation === null) {
            return ['fullyEmptied' => -1, 'totalLeftover' => PHP_INT_MAX];
        }

        return $this->totalLeftover($allocation, $stockMap);
    }
}
