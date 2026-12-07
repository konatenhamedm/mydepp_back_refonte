<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EtablissementTerrain;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EtablissementTerrain>
 */
class EtablissementTerrainRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EtablissementTerrain::class);
    }

    public function add(EtablissementTerrain $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(EtablissementTerrain $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @return list<EtablissementTerrain>
     */
    public function findByStatut(?string $statut = null, ?string $typeTerrain = null): array
    {
        $qb = $this->createQueryBuilder('t')->orderBy('t.id', 'DESC');
        if ($statut) {
            $qb->andWhere('t.statut = :s')->setParameter('s', $statut);
        }
        if ($typeTerrain === 'NON_RENSEIGNE') {
            $qb->andWhere('t.typeTerrain IS NULL');
        } elseif ($typeTerrain) {
            $qb->andWhere('t.typeTerrain = :type')->setParameter('type', $typeTerrain);
        }

        return $qb->getQuery()->getResult();
    }
}
