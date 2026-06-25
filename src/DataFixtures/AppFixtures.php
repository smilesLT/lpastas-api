<?php

namespace App\DataFixtures;

use App\Entity\Product;
use App\Entity\Warehouse;
use App\Entity\WarehouseStock;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

class AppFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        // Products
        $products = [
            ['name' => 'Laptop Stand', 'sku' => 'LAPTOP-STAND-01'],
            ['name' => 'Wireless Mouse', 'sku' => 'MOUSE-WL-01'],
            ['name' => 'Mechanical Keyboard', 'sku' => 'KB-MECH-01'],
            ['name' => 'USB-C Hub', 'sku' => 'HUB-USBC-01'],
            ['name' => 'Monitor 27"', 'sku' => 'MON-27-01'],
        ];

        $productEntities = [];
        foreach ($products as $data) {
            $product = new Product();
            $product->setName($data['name']);
            $product->setSku($data['sku']);
            $manager->persist($product);
            $productEntities[$data['sku']] = $product;
        }

        // Warehouses with real Lithuanian addresses and coordinates
        $warehouses = [
            [
                'name' => 'Vilnius Central Warehouse',
                'address' => 'Kalvarijų g. 125, Vilnius, Lithuania',
                'latitude' => 54.7104,
                'longitude' => 25.2798,
            ],
            [
                'name' => 'Kaunas Warehouse',
                'address' => 'Chemijos g. 29, Kaunas, Lithuania',
                'latitude' => 54.8985,
                'longitude' => 23.9136,
            ],
            [
                'name' => 'Klaipėda Warehouse',
                'address' => 'Nemuno g. 2, Klaipėda, Lithuania',
                'latitude' => 55.7033,
                'longitude' => 21.1443,
            ],
            [
                'name' => 'Šiauliai Warehouse',
                'address' => 'Pramonės g. 10, Šiauliai, Lithuania',
                'latitude' => 55.9349,
                'longitude' => 23.3137,
            ],
        ];

        $warehouseEntities = [];
        foreach ($warehouses as $data) {
            $warehouse = new Warehouse();
            $warehouse->setName($data['name']);
            $warehouse->setAddress($data['address']);
            $warehouse->setLatitude($data['latitude']);
            $warehouse->setLongitude($data['longitude']);
            $manager->persist($warehouse);
            $warehouseEntities[$data['name']] = $warehouse;
        }

        // Stock per warehouse
        // Designed to demonstrate all scenarios:
        // - full reservation from single warehouse
        // - reservation split across warehouses
        // - partial reservation (insufficient stock)
        // - recalculation after cancellation
        $stock = [
            'Vilnius Central Warehouse' => [
                'LAPTOP-STAND-01' => 10,
                'MOUSE-WL-01' => 5,
                'KB-MECH-01' => 0,
                'HUB-USBC-01' => 8,
                'MON-27-01' => 2,
            ],
            'Kaunas Warehouse' => [
                'LAPTOP-STAND-01' => 3,
                'MOUSE-WL-01' => 10,
                'KB-MECH-01' => 6,
                'HUB-USBC-01' => 0,
                'MON-27-01' => 1,
            ],
            'Klaipėda Warehouse' => [
                'LAPTOP-STAND-01' => 0,
                'MOUSE-WL-01' => 2,
                'KB-MECH-01' => 4,
                'HUB-USBC-01' => 5,
                'MON-27-01' => 0,
            ],
            'Šiauliai Warehouse' => [
                'LAPTOP-STAND-01' => 2,
                'MOUSE-WL-01' => 0,
                'KB-MECH-01' => 2,
                'HUB-USBC-01' => 3,
                'MON-27-01' => 0,
            ],
        ];

        foreach ($stock as $warehouseName => $products) {
            foreach ($products as $sku => $quantity) {
                $warehouseStock = new WarehouseStock();
                $warehouseStock->setWarehouse($warehouseEntities[$warehouseName]);
                $warehouseStock->setProduct($productEntities[$sku]);
                $warehouseStock->setQuantity($quantity);
                $manager->persist($warehouseStock);
            }
        }

        $manager->flush();
    }
}
