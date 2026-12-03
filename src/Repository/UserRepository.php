<?php


// src/Repository/UserRepository.php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function add(User $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(User $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Trouve un utilisateur par son login (email ou téléphone)
     */
    public function findOneByLogin(string $login): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.email = :login')
            ->setParameter('login', $login)
            ->getQuery()
            ->getOneOrNullResult();
    }

   

    public function findUserByTypeCode():array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.typeUser in (:type)')
            ->setParameter('type', ['INSTRUCTEUR-PROF', 'INSTRUCTEUR-SECOND-PROF'])
            ->getQuery()
            ->getResult();
    }
    public function findUserByTypeCodeEtab():array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.typeUser in (:type)')
            ->setParameter('type', ['INSTRUCTEUR-ETAB', 'INSTRUCTEUR-SECOND-ETAB'])
            ->getQuery()
            ->getResult();
    }
 

    /**
     * Trouve les utilisateurs actifs/inactifs
     */
    public function findByActiveStatus(bool $isActive): array
    {
        return $this->findBy(['isActive' => $isActive]);
    }

    /**
     * Met à jour le statut isActive
     */
    public function updateActiveStatus(User $user, bool $isActive): void
    {
        $user->setIsActive($isActive);
        $this->getEntityManager()->flush();
    }

    /**
     * Utilisé pour la mise à jour du mot de passe (PasswordUpgraderInterface)
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', get_class($user)));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }

    public function countActiveByEntreprise($entreprise): int
    {
        return $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.active = :active')
            ->andWhere('u.entreprise = :entreprise')
            ->setParameter('active', true)
            ->setParameter('entreprise', $entreprise)
            ->getQuery()
            ->getSingleScalarResult();
    }


   

    public function findActiveProfessionnelsByImputation(int $imputationId): array
    {
        return $this->createQueryBuilder('u')
            ->innerJoin('u.personne', 'p')
            ->leftJoin('App\Entity\Professionnel', 'pro', 'WITH', 'pro.id = p.id')
            ->andWhere('u.typeUser = :type')
            ->andWhere('pro.imputation = :imputationId')
            ->setParameter('type', 'PROFESSIONNEL')
            ->setParameter('imputationId', $imputationId)
            ->orderBy('u.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function getProfessionnelByetat($status)
    {
        $qb = $this->createQueryBuilder('u')
            ->innerJoin('u.personne', 'p')
            ->leftJoin('App\Entity\Professionnel', 'pro', 'WITH', 'pro.id = p.id')
            ->andWhere('p.status = :val')
            ->setParameter('val', $status);

//dd($status);
        if (in_array($status, ['attente', 'accepte', 'rejete', 'refuse'])) {
           // dd($status);

            $qb->andWhere('pro.code IS NULL OR pro.code = :emptyCode')
               ->setParameter('emptyCode', '');
        }

        return $qb->getQuery()->getResult();
    }

    public function findActiveProfessionnelsByImputationWithouParam()
    {
        return $this->createQueryBuilder('u')
            ->innerJoin('u.personne', 'p')
            /* ->leftJoin('p.imputation', 'i') */
            ->andWhere('p.actived = :active')


            ->andWhere('u.typeUser = :type')
            ->setParameter('type', 'PROFESSIONNEL')
            ->setParameter('active', 1)
            ->orderBy('u.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    //    /**
    //     * @return User[] Returns an array of User objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('u.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }



    public function getUserByRole()
    {

        return $this->createQueryBuilder('u')
            ->andWhere('u.roles LIKE :role')
            /* ->andWhere('u.typeUser = :typeUser') */
            // Les super admins (ROLE_SUPER_ADMIN, validation des décaissements de
            // retrait) ne doivent pas apparaître dans la liste des comptes admin
            // classique, même s'ils portent aussi ROLE_ADMIN.
            ->andWhere('u.roles NOT LIKE :superAdminRole')
            ->andWhere('u.deleteAt IS  NULL')
            ->setParameter('role', '%"ROLE_ADMIN"%')
            ->setParameter('superAdminRole', '%"ROLE_SUPER_ADMIN"%')
            /*  ->setParameter('typeUser', 'ADMINISTRATEUR') */
            ->orderBy("u.id","ASC")
            ->getQuery()
            ->getResult();
    }
    public function getUserByRoleExterne()
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.roles NOT LIKE :role')
            ->andWhere('u.deleteAt IS  NULL')
            // ->andWhere('u.typeUser = :typeUser') // si besoin
            ->setParameter('role', '%"ROLE_ADMIN"%')
            // ->setParameter('typeUser', 'ADMINISTRATEUR')
            ->orderBy("u.id","ASC")
            ->getQuery()
            ->getResult();
    }

    /**
     * Utilisateurs externes (non admin) : requête paginable côté SQL, recherche sur
     * e-mail, type, nom, prénoms et dénomination (pas de chargement de toute la table).
     */
    public function queryUserExterne(?string $search = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('u')
            ->leftJoin('u.personne', 'p')
            ->addSelect('p')
            ->leftJoin(\App\Entity\Professionnel::class, 'pro', 'WITH', 'pro.id = p.id')
            ->leftJoin(\App\Entity\Etablissement::class, 'etab', 'WITH', 'etab.id = p.id')
            ->andWhere('u.roles NOT LIKE :role')
            ->andWhere('u.deleteAt IS NULL')
            ->setParameter('role', '%"ROLE_ADMIN"%')
            ->orderBy('u.id', 'ASC');

        $search = trim((string) $search);
        if ($search !== '') {
            $qb->andWhere($qb->expr()->orX(
                'u.email LIKE :q',
                'u.typeUser LIKE :q',
                'pro.nom LIKE :q',
                'pro.prenoms LIKE :q',
                'etab.nom LIKE :q',
                'etab.prenoms LIKE :q',
                'etab.denomination LIKE :q'
            ))->setParameter('q', '%' . addcslashes($search, '%_\\') . '%');
        }

        return $qb;
    }

    public function getAllProfessionnelImputation($imputation)
    {

        //$professionnels = $userRepository->findBy(['typeUser' => 'PROFESSIONNEL','imputation'=> $id], ['id' => 'DESC']);

        return $this->createQueryBuilder('u')
            ->innerJoin('u.personne', 'p')
            ->andWhere('u.typeUser = :typeUser')
            ->andWhere('p.imputation = :imputation')
            ->setParameter('imputation', $imputation)
            ->setParameter('typeUser', 'PROFESSIONNEL')
            ->orderBy('u.id ', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
