<?php

namespace App\Repository;

use App\Entity\PlaqueImmatriculation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PlaqueImmatriculation>
 */
class PlaqueImmatriculationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlaqueImmatriculation::class);
    }

    public function add(PlaqueImmatriculation $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(PlaqueImmatriculation $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Retrouve une plaque déjà importée : par immatriculation si elle existe,
     * sinon par dénomination. Permet de réimporter une fiche sans changer
     * son token (les QR codes déjà imprimés restent valides).
     */
    public function findExisting(?string $immatriculation, string $denomination): ?PlaqueImmatriculation
    {
        if ($immatriculation) {
            $found = $this->findOneBy(['immatriculation' => $immatriculation]);
            if ($found) {
                return $found;
            }
        }

        return $this->findOneBy(['denomination' => $denomination]);
    }

    /**
     * @return PlaqueImmatriculation[]
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('p')
            ->orderBy('p.denomination', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Enregistre le relevé de pose et le téléphone sans passer par le PreUpdate de l'entité :
     * updated_at reste inchangé, car il date le contenu de la plaque (fiche, QR codes) et sert
     * de marque à la vérification visuelle de la plaque dans le back-office.
     */
    public function enregistrerPose(PlaqueImmatriculation $p): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(PlaqueImmatriculation::class, 'p')
            ->set('p.poseLatitude', ':lat')
            ->set('p.poseLongitude', ':lng')
            ->set('p.posePrecisionMetres', ':precision')
            ->set('p.poseAgentNom', ':agent')
            ->set('p.poseDate', ':date')
            ->set('p.telephoneEtablissement', ':tel')
            ->where('p.id = :id')
            ->setParameter('lat', $p->getPoseLatitude())
            ->setParameter('lng', $p->getPoseLongitude())
            ->setParameter('precision', $p->getPosePrecisionMetres())
            ->setParameter('agent', $p->getPoseAgentNom())
            ->setParameter('date', $p->getPoseDate(), 'datetime_immutable')
            ->setParameter('tel', $p->getTelephoneEtablissement())
            ->setParameter('id', $p->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Plaques dont la pose a été géolocalisée sur le terrain par un agent.
     *
     * @return PlaqueImmatriculation[]
     */
    public function findAvecPose(): array
    {
        return $this->queryAvecPose()->getQuery()->getResult();
    }

    /** Plaques dont la pose a été géolocalisée (recherche facultative), non exécutée. */
    public function queryAvecPose(?string $recherche = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->where('p.poseLatitude IS NOT NULL AND p.poseLongitude IS NOT NULL')
            ->orderBy('p.poseDate', 'DESC');
        if ($recherche) {
            $qb->andWhere('p.denomination LIKE :q OR p.immatriculation LIKE :q OR p.localisation LIKE :q OR p.poseAgentNom LIKE :q OR p.telephoneEtablissement LIKE :q')
                ->setParameter('q', $recherche);
        }

        return $qb;
    }

    /** Toutes les plaques (recherche facultative), triées par dénomination, non exécutée. */
    public function queryOrdered(?string $recherche = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')->orderBy('p.denomination', 'ASC')->addOrderBy('p.id', 'ASC');
        if ($recherche) {
            $qb->andWhere('p.denomination LIKE :q OR p.immatriculation LIKE :q OR p.nature LIKE :q OR p.localisation LIKE :q OR p.numeroDossier LIKE :q OR p.telephoneEtablissement LIKE :q')
                ->setParameter('q', $recherche);
        }

        return $qb;
    }
}
