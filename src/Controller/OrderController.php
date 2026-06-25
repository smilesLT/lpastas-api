<?php

namespace App\Controller;

use App\Repository\OrderRepository;
use App\Service\OrderService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Doctrine\ORM\EntityManagerInterface;

class OrderController extends AbstractController
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderRepository $orderRepository,
        private readonly \App\Repository\ProductRepository $productRepository,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/api/orders', name: 'api_orders_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        if (!isset($data['deliveryAddress']) || empty($data['items'])) {
            return $this->json([
                'error' => 'Validation failed',
                'violations' => ['deliveryAddress and items are required'],
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->orderService->createOrder($data['deliveryAddress'], $data['items']);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $order = $result['order'];
        $missing = $result['missing'];

        $response = $this->formatOrder($order);

        if (!empty($missing)) {
            $response['missing'] = array_map(fn($m) => [
                'sku' => $this->productRepository->find($m['productId'])->getSku(),
                'requested' => $m['requested'],
                'available' => $m['available'],
            ], $missing);
        }

        return $this->json($response, Response::HTTP_CREATED);
    }

    #[Route('/api/orders/{id}/ship', name: 'api_orders_ship', methods: ['POST'])]
    public function ship(int $id): JsonResponse
    {
        $order = $this->orderRepository->find($id);

        if ($order === null) {
            return $this->json(['error' => 'Order not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $order = $this->orderService->shipOrder($order);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->formatOrder($order));
    }

    #[Route('/api/orders/{id}/cancel', name: 'api_orders_cancel', methods: ['POST'])]
    public function cancel(int $id): JsonResponse
    {
        $order = $this->orderRepository->find($id);

        if ($order === null) {
            return $this->json(['error' => 'Order not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $order = $this->orderService->cancelOrder($order);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->formatOrder($order));
    }

    private function formatOrder(\App\Entity\Order $order): array
    {
        $items = [];
        foreach ($order->getOrderItems() as $item) {
            $items[] = [
                'sku' => $item->getProduct()->getSku(),
                'quantity' => $item->getQuantity(),
            ];
        }

        $reservations = [];
        $orderReservations = $this->em->getRepository(\App\Entity\OrderReservation::class)
            ->findBy(['order' => $order]);
        foreach ($orderReservations as $reservation) {
            $reservations[] = [
                'warehouse' => $reservation->getWarehouse()->getName(),
                'sku' => $reservation->getProduct()->getSku(),
                'quantity' => $reservation->getQuantity(),
            ];
        }

        return [
            'id' => $order->getId(),
            'status' => $order->getStatus(),
            'deliveryAddress' => $order->getDeliveryAddress(),
            'items' => $items,
            'reservations' => $reservations,
            'createdAt' => $order->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
