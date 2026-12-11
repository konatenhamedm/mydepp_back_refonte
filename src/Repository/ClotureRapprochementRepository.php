<?php

namespace App\Repository;

use App\Entity\ClotureRapprochement;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ClotureRapprochement>
 */
class ClotureRapprochementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ClotureRapprochement::class);
    }
}
