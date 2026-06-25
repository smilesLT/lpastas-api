<?php

namespace App\Repository;

use App\Entity\WarehouseStock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WarehouseStock>
 */
class WarehouseStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WarehouseStock::class);
    }

    public function findByProductIds(array $productIds): array
    {
        return $this->createQueryBuilder('ws')
            ->select('IDENTITY(ws.warehouse) as warehouseId, IDENTITY(ws.product) as productId, ws.quantity')
            ->where('ws.product IN (:productIds)')
            ->andWhere('ws.quantity > 0')
            ->setParameter('productIds', $productIds)
            ->getQuery()
            ->getArrayResult();
    }

    public function getWarehouseCoordinates(array $warehouseIds): array
    {
        $rows = $this->createQueryBuilder('ws')
            ->select('IDENTITY(ws.warehouse) as id, w.latitude, w.longitude')
            ->join('ws.warehouse', 'w')
            ->where('ws.warehouse IN (:ids)')
            ->setParameter('ids', $warehouseIds)
            ->groupBy('ws.warehouse, w.latitude, w.longitude')
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['id']] = [
                'latitude' => $row['latitude'],
                'longitude' => $row['longitude'],
            ];
        }

        return $result;
    }
}
