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
        return $this->queryByStatut($statut, $typeTerrain)->getQuery()->getResult();
    }

    /** Requête filtrée (statut, type de mission, recherche) non exécutée : paginable en SQL. */
    public function queryByStatut(?string $statut = null, ?string $typeTerrain = null, ?string $recherche = null): \Doctrine\ORM\QueryBuilder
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
        if ($recherche) {
            $qb->andWhere('t.nom LIKE :q OR t.agentNom LIKE :q OR t.commune LIKE :q OR t.quartier LIKE :q OR t.adresse LIKE :q OR t.whatsapp LIKE :q')
                ->setParameter('q', $recherche);
        }

        return $qb;
    }
}
