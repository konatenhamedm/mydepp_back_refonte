<?php

namespace App\Repository;

use App\Entity\Professionnel;
use App\Entity\Transaction;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Transaction>
 */
class TransactionRepository extends ServiceEntityRepository
{
    use TableInfoTrait;

    /**
     * Types de transaction correspondant à une adhésion professionnel (inscription initiale
     * ou renouvellement). Les statistiques admin/comptable ne doivent porter que sur celles-ci
     * (on exclut par ex. "OUVERTURE D'EXPLOITATION" qui concerne les établissements).
     */
    public const TYPES_ADHESION_PRO = ['NOUVELLE DEMANDE', 'RENOUVELLEMENT'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Transaction::class);
    }


    public function remove(Transaction $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function add(Transaction $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findLastTransactionByUser($userId): ?Transaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :userId')
            ->andWhere('t.state = :state')
            ->setParameter('state', 1)
            ->setParameter('userId', $userId)
            ->orderBy('t.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function montantTotal()
    {
        return $this->createQueryBuilder('t')
            ->select('SUM(t.montant) AS total')
            ->andWhere('t.state = :state')
            ->andWhere('t.type IN (:types)')
            ->setParameter('state', 1)
            ->setParameter('types', self::TYPES_ADHESION_PRO)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function feeTotal()
    {
        return $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.fee), 0) AS total')
            ->andWhere('t.state = :state')
            ->andWhere('t.type IN (:types)')
            ->setParameter('state', 1)
            ->setParameter('types', self::TYPES_ADHESION_PRO)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function transactionsEchoueesDuJour($tate)
    {
        $dateDebut = new \DateTimeImmutable('today'); // aujourd'hui à 00:00:00
        $dateFin = $dateDebut->modify('+1 day');      // demain à 00:00:00

        return $this->createQueryBuilder('t')
            ->where('t.type = :state')
            ->andWhere('t.createdAt >= :debut')
            ->andWhere('t.createdAt < :fin')
            ->setParameter('state', $tate)
            ->setParameter('debut', $dateDebut)
            ->setParameter('fin', $dateFin)
            ->getQuery()
            ->getResult();
    }

    public function nextNumero($annee)
    {
        $data = $this->lastNumero($annee);
        if ($data && $data['reference']) {
            $reference = $data['reference'];

            if (strpos($reference, '-') !== false) {
                [, $numero] = explode('-', $reference);
                $numero = ltrim($numero, '0');
            } else {
                $numero = 0;
            }
        } else {
            $numero = 0;
        }


        $code = "UP";
        $chrono = str_pad($numero + 1, 4, '0', STR_PAD_LEFT);
        $annee = substr($annee, -2);



        return "{$code}{$annee}-{$chrono}";
    }




    public function getHistorique()
    {
        $em = $this->getEntityManager();
        $connection = $em->getConnection();
        $transaction = $this->getTableName(Transaction::class, $em);
        $user = $this->getTableName(User::class, $em);
        $professionnel = $this->getTableName(Professionnel::class, $em);


        $sql = <<<SQL
        SELECT *
        FROM {$transaction} p
        JOIN {$user} u ON u.id = p.user_id
        /* JOIN {$professionnel} pr ON pr.user_id = u.id */
        SQL;

        $stmt = $connection->executeQuery($sql);

        return $stmt->fetchAllAssociative();
    }


    public function getAllTransaction($type): array
    {
        if ($type == 'admin') {
            $query = $this->createQueryBuilder('t')
            ->innerJoin('t.user', 'u')
                ->andWhere('t.user is not null')
                ->andWhere('t.state = :state')
                ->setParameter('state', 1)
                ->orderBy('t.id', 'ASC');
        } else {
            $query = $this->createQueryBuilder('t')
            ->innerJoin('t.user', 'u')
                ->andWhere('t.user is not null')
                ->andWhere('t.state = :state')
                ->andWhere('t.typeUser = :type')
                ->setParameter('state', 1)
                ->setParameter('type', $type)
                ->orderBy('t.id', 'ASC');

        }

        return $query->getQuery()->getResult();
    }
    public function getAllTransactionByUser($user): array
    {
        return $this->createQueryBuilder('t')
            ->innerJoin('t.user', 'u')
            ->andWhere('t.user = :user')
            ->setParameter('user', $user)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    public function getComptableBilanData($startDate = null, $endDate = null, $professionId = null, $regionId = null): array
    {
        $em = $this->getEntityManager();
        $conn = $em->getConnection();

        $transactionTable = $this->getTableName(Transaction::class, $em);
        $userTable = $this->getTableName(\App\Entity\User::class, $em);
        $personneTable = $this->getTableName(\App\Entity\Entite::class, $em);
        $professionnelTable = $this->getTableName(\App\Entity\Professionnel::class, $em);
        $professionTable = $this->getTableName(\App\Entity\Profession::class, $em);
        $regionTable = $this->getTableName(\App\Entity\Region::class, $em);

        $sql = "
            SELECT 
                t.id, 
                t.montant, 
                t.state, 
                t.channel, 
                t.type_user as typeUser, 
                t.created_at as createdAt,
                prof.libelle as professionLibelle,
                reg.libelle as regionLibelle
            FROM {$transactionTable} t
            LEFT JOIN {$userTable} u ON t.user_id = u.id
            LEFT JOIN {$personneTable} p ON u.personne_id = p.id
            LEFT JOIN {$professionnelTable} mp ON p.id = mp.id
            LEFT JOIN {$professionTable} prof ON mp.profession_id = prof.id
            LEFT JOIN {$regionTable} reg ON mp.region_id = reg.id
            WHERE t.state IN (-1, 0, 1)
            AND t.type IN (:adhesionTypes)
        ";

        $params = [
            'adhesionTypes' => self::TYPES_ADHESION_PRO,
        ];

        if ($startDate) {
            $sql .= " AND t.created_at >= :startDate";
            $params['startDate'] = $startDate . ' 00:00:00';
        }

        if ($endDate) {
            $sql .= " AND t.created_at <= :endDate";
            $params['endDate'] = $endDate . ' 23:59:59';
        }

        if ($professionId) {
            $sql .= " AND mp.profession_id = :professionId";
            $params['professionId'] = $professionId;
        }

        if ($regionId) {
            $sql .= " AND mp.region_id = :regionId";
            $params['regionId'] = $regionId;
        }

        $sql .= " ORDER BY t.created_at DESC";

        $stmt = $conn->executeQuery($sql, $params, [
            'adhesionTypes' => \Doctrine\DBAL\Connection::PARAM_STR_ARRAY,
        ]);
        return $stmt->fetchAllAssociative();
    }

    public function getFilteredTransactions($type, $search = null, $montant = null, $startDate = null, $endDate = null, $professionId = null, $state = null): array
    {
        return $this->getFilteredTransactionsQb($type, $search, $montant, $startDate, $endDate, $professionId, $state)->getQuery()->getResult();
    }

    /** Requête filtrée (non exécutée) : permet la pagination en SQL. */
    public function getFilteredTransactionsQb($type, $search = null, $montant = null, $startDate = null, $endDate = null, $professionId = null, $state = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->innerJoin('t.user', 'u')
            ->leftJoin('u.personne', 'p')
            ->addSelect('u', 'p')
            ->andWhere('t.user IS NOT NULL');

        if ($type !== 'admin') {
            $qb->andWhere('t.typeUser = :type')
               ->setParameter('type', $type);
        }

        if ($montant !== null && $montant !== '' && $montant !== 'all') {
            $qb->andWhere('t.montant = :montant')
               ->setParameter('montant', $montant);
        }

        if ($startDate) {
            $qb->andWhere('t.createdAt >= :startDate')
               ->setParameter('startDate', new \DateTime($startDate . ' 00:00:00'));
        }

        if ($endDate) {
            $qb->andWhere('t.createdAt <= :endDate')
               ->setParameter('endDate', new \DateTime($endDate . ' 23:59:59'));
        }

        if ($professionId) {
            $qb->innerJoin('App\Entity\Professionnel', 'mp', 'WITH', 'p.id = mp.id')
               ->andWhere('mp.profession = :professionId')
               ->setParameter('professionId', $professionId);
        }

        if ($search) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->like('t.reference', ':search'),
                $qb->expr()->like('t.type', ':search'),
                $qb->expr()->like('t.channel', ':search'),
                $qb->expr()->like('u.email', ':search'),
                $qb->expr()->like('p.nom', ':search'),
                $qb->expr()->like('p.prenoms', ':search')
            ))->setParameter('search', '%' . $search . '%');
        }

        if ($state !== null && $state !== '') {
            $qb->andWhere('t.state = :state')
               ->setParameter('state', (int)$state);
        } else {
            // Include both 0 and 1 if no state filter is provided, or you can leave this out to include all.
            // Let's filter to only 0 or 1.
            $qb->andWhere('t.state IN (0, 1)');
        }

        $qb->orderBy('t.id', 'DESC');

        return $qb;
    }

    public function getFilteredTransactionsKpis($type, $search = null, $montant = null, $startDate = null, $endDate = null, $professionId = null, $state = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->innerJoin('t.user', 'u')
            ->leftJoin('u.personne', 'p')
            ->andWhere('t.user IS NOT NULL');

        if ($type !== 'admin') {
            $qb->andWhere('t.typeUser = :type')
               ->setParameter('type', $type);
        }

        if ($montant !== null && $montant !== '' && $montant !== 'all') {
            $qb->andWhere('t.montant = :montant')
               ->setParameter('montant', $montant);
        }

        if ($startDate) {
            $qb->andWhere('t.createdAt >= :startDate')
               ->setParameter('startDate', new \DateTime($startDate . ' 00:00:00'));
        }

        if ($endDate) {
            $qb->andWhere('t.createdAt <= :endDate')
               ->setParameter('endDate', new \DateTime($endDate . ' 23:59:59'));
        }

        if ($professionId) {
            $qb->innerJoin('App\Entity\Professionnel', 'mp', 'WITH', 'p.id = mp.id')
               ->andWhere('mp.profession = :professionId')
               ->setParameter('professionId', $professionId);
        }

        if ($search) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->like('t.reference', ':search'),
                $qb->expr()->like('t.type', ':search'),
                $qb->expr()->like('t.channel', ':search'),
                $qb->expr()->like('u.email', ':search'),
                $qb->expr()->like('p.nom', ':search'),
                $qb->expr()->like('p.prenoms', ':search')
            ))->setParameter('search', '%' . $search . '%');
        }

        if ($state !== null && $state !== '') {
            $qb->andWhere('t.state = :state')
               ->setParameter('state', (int)$state);
        } else {
            $qb->andWhere('t.state IN (0, 1)');
        }

        $r = $qb->select(
            'COALESCE(SUM(CASE WHEN t.state = 1 THEN t.montant ELSE 0 END), 0) AS montantTotal',
            'COALESCE(SUM(CASE WHEN t.state = 1 THEN 1 ELSE 0 END), 0) AS nombreSuccess',
            'COALESCE(SUM(CASE WHEN t.state = 0 THEN 1 ELSE 0 END), 0) AS nombreFail'
        )->getQuery()->getSingleResult();

        return [
            'montantTotal' => (int) $r['montantTotal'],
            'nombreSuccess' => (int) $r['nombreSuccess'],
            'nombreFail' => (int) $r['nombreFail'],
        ];
    }



    

    //    /**
    //     * @return Transaction[] Returns an array of Transaction objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('t')
    //            ->andWhere('t.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('t.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?Transaction
    //    {
    //        return $this->createQueryBuilder('t')
    //            ->andWhere('t.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
