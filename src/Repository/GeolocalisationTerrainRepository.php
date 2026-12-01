<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GeolocalisationTerrain;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GeolocalisationTerrain>
 */
class GeolocalisationTerrainRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GeolocalisationTerrain::class);
    }

    public function add(GeolocalisationTerrain $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Dernier relevé de chaque établissement donné.
     *
     * @param list<int> $etablissementIds
     * @return array<int, GeolocalisationTerrain> indexé par id d'établissement
     */
    public function derniersParEtablissement(array $etablissementIds): array
    {
        if ($etablissementIds === []) {
            return [];
        }

        $logs = $this->createQueryBuilder('g')
            ->where('IDENTITY(g.etablissement) IN (:ids)')
            ->setParameter('ids', $etablissementIds)
            ->orderBy('g.id', 'DESC')
            ->getQuery()->getResult();

        $out = [];
        foreach ($logs as $g) {
            $out[$g->getEtablissement()->getId()] ??= $g;
        }

        return $out;
    }
}
