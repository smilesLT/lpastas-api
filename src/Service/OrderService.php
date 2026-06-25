<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderReservation;
use App\Entity\ReservationHistory;
use App\Message\RecalculateReservationsMessage;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\WarehouseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class OrderService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AllocationService $allocationService,
        private readonly GeocodingService $geocodingService,
        private readonly ProductRepository $productRepository,
        private readonly WarehouseRepository $warehouseRepository,
        private readonly MessageBusInterface $messageBus,
    ) {}

    public function createOrder(string $deliveryAddress, array $items): array
    {
        $coordinates = $this->geocodingService->geocode($deliveryAddress);
        $orderItems = $this->resolveItems($items);

        $result = $this->allocationService->allocate(
            $orderItems,
            $coordinates['latitude'],
            $coordinates['longitude']
        );

        if (empty($result['allocation']) && !empty($result['missing'])) {
            throw new \DomainException('Order cannot be fulfilled with current stock levels.');
        }

        $order = new Order();
        $order->setDeliveryAddress($deliveryAddress);
        $order->setLatitude($coordinates['latitude']);
        $order->setLongitude($coordinates['longitude']);
        $order->setStatus(empty($result['missing']) ? Order::STATUS_RESERVED : Order::STATUS_PARTIALLY_RESERVED);

        $this->em->persist($order);

        foreach ($orderItems as $item) {
            $orderItem = new OrderItem();
            $orderItem->setOrder($order);
            $orderItem->setProduct($this->productRepository->find($item['productId']));
            $orderItem->setQuantity($item['quantity']);
            $this->em->persist($orderItem);
        }

        $this->persistReservations($order, $result['allocation'], ReservationHistory::ACTION_RESERVED);

        $this->em->flush();
        $this->em->refresh($order);

        return [
            'order' => $order,
            'missing' => $result['missing'],
        ];
    }

    public function shipOrder(Order $order): Order
    {
        if ($order->getStatus() !== Order::STATUS_RESERVED) {
            throw new \DomainException('Only reserved orders can be shipped.');
        }

        $reservations = $this->em->getRepository(OrderReservation::class)->findBy(['order' => $order]);

        foreach ($reservations as $reservation) {
            $stock = $this->em->getRepository(\App\Entity\WarehouseStock::class)->findOneBy([
                'warehouse' => $reservation->getWarehouse(),
                'product' => $reservation->getProduct(),
            ]);

            $stock->setQuantity($stock->getQuantity() - $reservation->getQuantity());

            $history = new ReservationHistory();
            $history->setOrder($order);
            $history->setWarehouse($reservation->getWarehouse());
            $history->setProduct($reservation->getProduct());
            $history->setQuantity($reservation->getQuantity());
            $history->setAction(ReservationHistory::ACTION_SHIPPED);
            $this->em->persist($history);

            $this->em->remove($reservation);
        }

        $order->setStatus(Order::STATUS_SHIPPED);
        $this->em->flush();

        return $order;
    }

    public function cancelOrder(Order $order): Order
    {
        if ($order->getStatus() !== Order::STATUS_RESERVED) {
            throw new \DomainException('Only reserved orders can be cancelled.');
        }

        $reservations = $this->em->getRepository(OrderReservation::class)->findBy(['order' => $order]);

        foreach ($reservations as $reservation) {
            $history = new ReservationHistory();
            $history->setOrder($order);
            $history->setWarehouse($reservation->getWarehouse());
            $history->setProduct($reservation->getProduct());
            $history->setQuantity($reservation->getQuantity());
            $history->setAction(ReservationHistory::ACTION_CANCELLED);
            $this->em->persist($history);

            $this->em->remove($reservation);
        }

        $order->setStatus(Order::STATUS_CANCELLED);
        $this->em->flush();

        $this->messageBus->dispatch(new RecalculateReservationsMessage($order->getId()));

        return $order;
    }

    public function persistReservations(Order $order, array $allocation, string $action): void
    {
        $warehouses = [];
        $products = [];

        foreach ($allocation as $item) {
            if (!isset($warehouses[$item['warehouseId']])) {
                $warehouses[$item['warehouseId']] = $this->warehouseRepository->find($item['warehouseId']);
            }
            if (!isset($products[$item['productId']])) {
                $products[$item['productId']] = $this->productRepository->find($item['productId']);
            }

            $reservation = new OrderReservation();
            $reservation->setOrder($order);
            $reservation->setWarehouse($warehouses[$item['warehouseId']]);
            $reservation->setProduct($products[$item['productId']]);
            $reservation->setQuantity($item['quantity']);
            $this->em->persist($reservation);

            $history = new ReservationHistory();
            $history->setOrder($order);
            $history->setWarehouse($warehouses[$item['warehouseId']]);
            $history->setProduct($products[$item['productId']]);
            $history->setQuantity($item['quantity']);
            $history->setAction($action);
            $this->em->persist($history);
        }
    }

    private function resolveItems(array $items): array
    {
        $resolved = [];
        foreach ($items as $item) {
            $product = $this->productRepository->findOneBy(['sku' => $item['sku']]);
            if ($product === null) {
                throw new \DomainException(sprintf('Product with SKU "%s" not found.', $item['sku']));
            }
            $resolved[] = [
                'productId' => $product->getId(),
                'quantity' => $item['quantity'],
            ];
        }

        return $resolved;
    }
}
