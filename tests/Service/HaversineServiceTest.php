<?php

namespace App\Tests\Service;

use App\Service\HaversineService;
use PHPUnit\Framework\TestCase;

class HaversineServiceTest extends TestCase
{
    private HaversineService $service;

    protected function setUp(): void
    {
        $this->service = new HaversineService();
    }

    public function testDistanceBetweenSamePointIsZero(): void
    {
        $distance = $this->service->calculate(54.6872, 25.2797, 54.6872, 25.2797);
        $this->assertEqualsWithDelta(0.0, $distance, 0.001);
    }

    public function testDistanceBetweenVilniusAndKaunas(): void
    {
        // Vilnius to Kaunas is approximately 90 km straight-line distance
        $distance = $this->service->calculate(54.6872, 25.2797, 54.8985, 23.9136);
        $this->assertEqualsWithDelta(90.0, $distance, 2.0);
    }

    public function testDistanceIsSymmetric(): void
    {
        $d1 = $this->service->calculate(54.6872, 25.2797, 54.8985, 23.9136);
        $d2 = $this->service->calculate(54.8985, 23.9136, 54.6872, 25.2797);
        $this->assertEqualsWithDelta($d1, $d2, 0.001);
    }

    public function testDistanceIsPositive(): void
    {
        $distance = $this->service->calculate(54.6872, 25.2797, 55.7033, 21.1443);
        $this->assertGreaterThan(0, $distance);
    }
}
