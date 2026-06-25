<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderReservation;
use App\Entity\ReservationHistory;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;

class RecalculationService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrderRepository $orderRepository,
        private readonly AllocationService $allocationService,
        private readonly OrderService $orderService,
    ) {}

    public function recalculate(int $cancelledOrderId): void
    {
        $reservedOrders = $this->orderRepository->findBy(['status' => Order::STATUS_RESERVED]);

        foreach ($reservedOrders as $order) {
            if ($order->getId() === $cancelledOrderId) {
                continue;
            }

            $items = $this->resolveOrderItems($order);

            $result = $this->allocationService->allocate(
                $items,
                $order->getLatitude(),
                $order->getLongitude()
            );

            $newAllocation = $result['allocation'];

            if (empty($newAllocation)) {
                continue;
            }

            if (!$this->isImprovement($order, $newAllocation)) {
                continue;
            }

            $this->reallocate($order, $newAllocation);
        }

        $this->em->flush();
    }

    private function resolveOrderItems(Order $order): array
    {
        $items = [];
        foreach ($order->getOrderItems() as $item) {
            $items[] = [
                'productId' => $item->getProduct()->getId(),
                'quantity' => $item->getQuantity(),
            ];
        }

        return $items;
    }

    private function isImprovement(Order $order, array $newAllocation): bool
    {
        $reservations = $this->em->getRepository(OrderReservation::class)->findBy(['order' => $order]);

        $currentWarehouseIds = [];
        foreach ($reservations as $reservation) {
            $currentWarehouseIds[$reservation->getWarehouse()->getId()] = true;
        }

        $newWarehouseIds = [];
        foreach ($newAllocation as $item) {
            $newWarehouseIds[$item['warehouseId']] = true;
        }

        return count($newWarehouseIds) < count($currentWarehouseIds);
    }

    private function reallocate(Order $order, array $newAllocation): void
    {
        $reservations = $this->em->getRepository(OrderReservation::class)->findBy(['order' => $order]);

        foreach ($reservations as $reservation) {
            $history = new ReservationHistory();
            $history->setOrder($order);
            $history->setWarehouse($reservation->getWarehouse());
            $history->setProduct($reservation->getProduct());
            $history->setQuantity($reservation->getQuantity());
            $history->setAction(ReservationHistory::ACTION_REALLOCATED);
            $this->em->persist($history);

            $this->em->remove($reservation);
        }

        $this->orderService->persistReservations($order, $newAllocation, ReservationHistory::ACTION_RESERVED);
    }
}
