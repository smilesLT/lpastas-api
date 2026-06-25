<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class OrderControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $em->createQuery('DELETE FROM App\Entity\ReservationHistory')->execute();
        $em->createQuery('DELETE FROM App\Entity\OrderReservation')->execute();
        $em->createQuery('DELETE FROM App\Entity\OrderItem')->execute();
        $em->createQuery('DELETE FROM App\Entity\Order o')->execute();
        $em->createQuery('DELETE FROM App\Entity\WarehouseStock')->execute();
        $em->createQuery('DELETE FROM App\Entity\Warehouse')->execute();
        $em->createQuery('DELETE FROM App\Entity\Product')->execute();
        $this->seedData($em);
    }

    private function seedData($em): void
    {
        $product1 = new \App\Entity\Product();
        $product1->setName('Laptop Stand');
        $product1->setSku('LAPTOP-STAND-01');
        $em->persist($product1);

        $product2 = new \App\Entity\Product();
        $product2->setName('Wireless Mouse');
        $product2->setSku('MOUSE-WL-01');
        $em->persist($product2);

        $product3 = new \App\Entity\Product();
        $product3->setName('Mechanical Keyboard');
        $product3->setSku('KB-MECH-01');
        $em->persist($product3);

        $warehouse = new \App\Entity\Warehouse();
        $warehouse->setName('Vilnius Warehouse');
        $warehouse->setAddress('Kalvarijų g. 125, Vilnius, Lithuania');
        $warehouse->setLatitude(54.7104);
        $warehouse->setLongitude(25.2798);
        $em->persist($warehouse);

        $stock1 = new \App\Entity\WarehouseStock();
        $stock1->setWarehouse($warehouse);
        $stock1->setProduct($product1);
        $stock1->setQuantity(10);
        $em->persist($stock1);

        $stock2 = new \App\Entity\WarehouseStock();
        $stock2->setWarehouse($warehouse);
        $stock2->setProduct($product2);
        $stock2->setQuantity(10);
        $em->persist($stock2);

        $em->flush();
    }

    private function createOrder(array $items = null): array
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'deliveryAddress' => 'Gedimino pr. 9, Vilnius, Lithuania',
                'items' => $items ?? [
                        ['sku' => 'LAPTOP-STAND-01', 'quantity' => 2],
                    ],
            ])
        );

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    public function testCreateOrderReturns201WithReservations(): void
    {
        $response = $this->createOrder();

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('reserved', $response['status']);
        $this->assertNotEmpty($response['reservations']);
        $this->assertSame('LAPTOP-STAND-01', $response['reservations'][0]['sku']);
    }

    public function testCreateOrderReturns400WhenMissingFields(): void
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['items' => []])
        );

        $this->assertResponseStatusCodeSame(400);
    }

    public function testCreateOrderReturns422WhenInsufficientStock(): void
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'deliveryAddress' => 'Gedimino pr. 9, Vilnius, Lithuania',
                'items' => [['sku' => 'LAPTOP-STAND-01', 'quantity' => 999]],
            ])
        );

        $this->assertResponseStatusCodeSame(422);
    }

    public function testShipOrderReturnsShippedStatus(): void
    {
        $order = $this->createOrder();
        $id = $order['id'];

        $this->client->request('POST', "/api/orders/{$id}/ship");

        $this->assertResponseStatusCodeSame(200);
        $response = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('shipped', $response['status']);
    }

    public function testShipOrderReturns404ForUnknownOrder(): void
    {
        $this->client->request('POST', '/api/orders/99999/ship');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testShipOrderReturns422ForAlreadyShippedOrder(): void
    {
        $order = $this->createOrder();
        $id = $order['id'];

        $this->client->request('POST', "/api/orders/{$id}/ship");
        $this->client->request('POST', "/api/orders/{$id}/ship");

        $this->assertResponseStatusCodeSame(422);
    }

    public function testCancelOrderReturnsCancelledStatus(): void
    {
        $order = $this->createOrder();
        $id = $order['id'];

        $this->client->request('POST', "/api/orders/{$id}/cancel");

        $this->assertResponseStatusCodeSame(200);
        $response = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('cancelled', $response['status']);
    }

    public function testCancelOrderReturns404ForUnknownOrder(): void
    {
        $this->client->request('POST', '/api/orders/99999/cancel');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testPartialReservationWhenSomeStockMissing(): void
    {
        $response = $this->createOrder([
            ['sku' => 'LAPTOP-STAND-01', 'quantity' => 2],
            ['sku' => 'KB-MECH-01', 'quantity' => 1], // not in fixtures, no stock
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('partially_reserved', $response['status']);
        $this->assertNotEmpty($response['missing']);
        $this->assertSame('KB-MECH-01', $response['missing'][0]['sku']);
    }
}
