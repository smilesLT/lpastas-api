<?php

namespace App\Tests\Service;

use App\Repository\WarehouseStockRepository;
use App\Service\AllocationService;
use App\Service\HaversineService;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class AllocationServiceTest extends TestCase
{
    private AllocationService $service;
    private WarehouseStockRepository $stockRepository;

    protected function setUp(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $this->stockRepository = $this->getMockBuilder(WarehouseStockRepository::class)
            ->setConstructorArgs([$registry])
            ->onlyMethods(['findByProductIds', 'getWarehouseCoordinates'])
            ->getMock();

        $this->service = new AllocationService($this->stockRepository, new HaversineService());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAllocatesFromSingleClosestWarehouse(): void
    {
        $this->stockRepository->method('findByProductIds')->willReturn([
            ['productId' => 1, 'warehouseId' => 1, 'quantity' => 10],
            ['productId' => 1, 'warehouseId' => 2, 'quantity' => 10],
        ]);

        $this->stockRepository->method('getWarehouseCoordinates')->willReturn([
            1 => ['latitude' => 54.6872, 'longitude' => 25.2797], // Vilnius
            2 => ['latitude' => 54.8985, 'longitude' => 23.9136], // Kaunas
        ]);

        $result = $this->service->allocate(
            [['productId' => 1, 'quantity' => 3]],
            54.6872, // delivery in Vilnius
            25.2797
        );

        $this->assertEmpty($result['missing']);
        $this->assertCount(1, $result['allocation']);
        $this->assertSame(1, $result['allocation'][0]['warehouseId']); // Vilnius warehouse
        $this->assertSame(3, $result['allocation'][0]['quantity']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAllocatesFromMultipleWarehousesWhenNeeded(): void
    {
        $this->stockRepository->method('findByProductIds')->willReturn([
            ['productId' => 1, 'warehouseId' => 1, 'quantity' => 3],
            ['productId' => 1, 'warehouseId' => 2, 'quantity' => 5],
        ]);

        $this->stockRepository->method('getWarehouseCoordinates')->willReturn([
            1 => ['latitude' => 54.6872, 'longitude' => 25.2797],
            2 => ['latitude' => 54.8985, 'longitude' => 23.9136],
        ]);

        $result = $this->service->allocate(
            [['productId' => 1, 'quantity' => 7]],
            54.6872,
            25.2797
        );

        $this->assertEmpty($result['missing']);
        $this->assertCount(2, $result['allocation']);
        $totalAllocated = array_sum(array_column($result['allocation'], 'quantity'));
        $this->assertSame(7, $totalAllocated);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReturnsNullAllocationWhenInsufficientStock(): void
    {
        $this->stockRepository->method('findByProductIds')->willReturn([
            ['productId' => 1, 'warehouseId' => 1, 'quantity' => 2],
        ]);

        $this->stockRepository->method('getWarehouseCoordinates')->willReturn([
            1 => ['latitude' => 54.6872, 'longitude' => 25.2797],
        ]);

        $result = $this->service->allocate(
            [['productId' => 1, 'quantity' => 5]],
            54.6872,
            25.2797
        );

        $this->assertEmpty($result['allocation']);
        $this->assertNotEmpty($result['missing']);
        $this->assertSame(1, $result['missing'][0]['productId']);
        $this->assertSame(5, $result['missing'][0]['requested']);
        $this->assertSame(2, $result['missing'][0]['available']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testPartialAllocationWhenSomeProductsUnavailable(): void
    {
        $this->stockRepository->method('findByProductIds')->willReturn([
            ['productId' => 1, 'warehouseId' => 1, 'quantity' => 10],
            // product 2 has no stock
        ]);

        $this->stockRepository->method('getWarehouseCoordinates')->willReturn([
            1 => ['latitude' => 54.6872, 'longitude' => 25.2797],
        ]);

        $result = $this->service->allocate(
            [
                ['productId' => 1, 'quantity' => 3],
                ['productId' => 2, 'quantity' => 2],
            ],
            54.6872,
            25.2797
        );

        $this->assertNotEmpty($result['allocation']);
        $this->assertNotEmpty($result['missing']);
        $this->assertSame(2, $result['missing'][0]['productId']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testPrefersFewerWarehousesOverDistance(): void
    {
        // Both warehouses can fulfil alone — should pick single warehouse (fewer), then closest
        $this->stockRepository->method('findByProductIds')->willReturn([
            ['productId' => 1, 'warehouseId' => 1, 'quantity' => 10],
            ['productId' => 1, 'warehouseId' => 2, 'quantity' => 10],
        ]);

        $this->stockRepository->method('getWarehouseCoordinates')->willReturn([
            1 => ['latitude' => 54.6872, 'longitude' => 25.2797], // closer
            2 => ['latitude' => 54.8985, 'longitude' => 23.9136], // farther
        ]);

        $result = $this->service->allocate(
            [['productId' => 1, 'quantity' => 5]],
            54.6872,
            25.2797
        );

        $this->assertEmpty($result['missing']);
        $this->assertCount(1, $result['allocation']);
        $this->assertSame(1, $result['allocation'][0]['warehouseId']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testPrefersLeastLeftoverWhenDistanceEqual(): void
    {
        // Both warehouses at same distance — should prefer one with least leftover
        $this->stockRepository->method('findByProductIds')->willReturn([
            ['productId' => 1, 'warehouseId' => 1, 'quantity' => 5], // exact fit, leftover 0
            ['productId' => 1, 'warehouseId' => 2, 'quantity' => 10], // leftover 5
        ]);

        $this->stockRepository->method('getWarehouseCoordinates')->willReturn([
            1 => ['latitude' => 54.6872, 'longitude' => 25.2797],
            2 => ['latitude' => 54.6872, 'longitude' => 25.2797], // same coordinates
        ]);

        $result = $this->service->allocate(
            [['productId' => 1, 'quantity' => 5]],
            54.6872,
            25.2797
        );

        $this->assertEmpty($result['missing']);
        $this->assertCount(1, $result['allocation']);
        $this->assertSame(1, $result['allocation'][0]['warehouseId']); // warehouse with exact fit
    }
}
