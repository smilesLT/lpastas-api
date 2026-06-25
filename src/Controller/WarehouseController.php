<?php

namespace App\Controller;

use App\Repository\WarehouseRepository;
use App\Repository\WarehouseStockRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class WarehouseController extends AbstractController
{
    public function __construct(
        private readonly WarehouseRepository $warehouseRepository,
        private readonly WarehouseStockRepository $warehouseStockRepository,
    ) {}

    #[Route('/api/warehouses', name: 'api_warehouses_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $warehouses = $this->warehouseRepository->findAll();

        $result = [];
        foreach ($warehouses as $warehouse) {
            $stock = $this->warehouseStockRepository->findBy(['warehouse' => $warehouse]);

            $stockData = [];
            foreach ($stock as $item) {
                $stockData[] = [
                    'sku' => $item->getProduct()->getSku(),
                    'name' => $item->getProduct()->getName(),
                    'quantity' => $item->getQuantity(),
                ];
            }

            $result[] = [
                'id' => $warehouse->getId(),
                'name' => $warehouse->getName(),
                'address' => $warehouse->getAddress(),
                'stock' => $stockData,
            ];
        }

        return $this->json($result);
    }
}
