<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ModeleMessageRetrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ModeleMessageRetrait>
 */
class ModeleMessageRetraitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModeleMessageRetrait::class);
    }

    public function add(ModeleMessageRetrait $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(ModeleMessageRetrait $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Garantit que les modèles standards existent dès la première ouverture de l'écran.
     *
     * @return list<ModeleMessageRetrait>
     */
    public function findAllWithDefaults(?string $type = null): array
    {
        $count = (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->getQuery()
            ->getSingleScalarResult();

        if ($count === 0) {
            $this->seedDefaults();
        }

        $qb = $this->createQueryBuilder('m')
            ->where('m.actif = :actif')
            ->setParameter('actif', true)
            ->orderBy('m.estParDefaut', 'DESC')
            ->addOrderBy('m.id', 'ASC');

        if ($type !== null && $type !== '') {
            $qb->andWhere('m.type = :type')->setParameter('type', $type);
        }

        return $qb->getQuery()->getResult();
    }

    public function clearDefaultForType(string $type, ?int $exceptId = null): void
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->update(ModeleMessageRetrait::class, 'm')
            ->set('m.estParDefaut', ':false')
            ->where('m.type = :type')
            ->setParameter('false', false)
            ->setParameter('type', $type);

        if ($exceptId !== null) {
            $qb->andWhere('m.id != :id')->setParameter('id', $exceptId);
        }

        $qb->getQuery()->execute();
    }

    private function seedDefaults(): void
    {
        $defaults = [
            [
                'titre' => 'Carte prête — Convocation standard (Porte 16)',
                'type' => ModeleMessageRetrait::TYPE_CARTE_PRETE,
                'sujet' => 'Votre carte professionnelle est prête - DEPPS',
                'badge' => 'Carte professionnelle prête',
                'contenu' => "À l'issue de la session du comité de recensement, votre demande a obtenu une suite favorable.\n\nÀ cet effet, vous êtes prié(e) de passer à la Direction des Établissements Privés et des Professions Sanitaires (DEPPS), porte 16, muni(e) d'une pièce d'identité, pour retirer votre carte professionnelle ({code}).",
                'estParDefaut' => true,
            ],
            [
                'titre' => 'Relance — Carte professionnelle en attente de retrait',
                'type' => ModeleMessageRetrait::TYPE_CARTE_PRETE,
                'sujet' => 'Rappel : Retrait de votre carte professionnelle - DEPPS',
                'badge' => 'Rappel retrait de carte',
                'contenu' => "Votre carte professionnelle ({profession} — {code}) est disponible et en attente de retrait dans nos locaux.\n\nNous vous invitons à passer la retirer dans les meilleurs délais à la Direction des Établissements Privés et des Professions Sanitaires (DEPPS), porte 16.",
                'estParDefaut' => false,
            ],
            [
                'titre' => 'Dossier incomplet — Demande de régularisation',
                'type' => ModeleMessageRetrait::TYPE_DOSSIER_INCOMPLET,
                'sujet' => 'Votre dossier est incomplet - DEPPS',
                'badge' => 'Dossier incomplet',
                'contenu' => "Après examen par nos services, votre dossier a été jugé incomplet.\n\n{motif}\n\nNous vous invitons à vous connecter à votre espace E-DEPPS pour compléter votre dossier dans les meilleurs délais.",
                'estParDefaut' => true,
            ],
        ];

        $em = $this->getEntityManager();
        foreach ($defaults as $row) {
            $m = new ModeleMessageRetrait();
            $m->setTitre($row['titre']);
            $m->setType($row['type']);
            $m->setSujet($row['sujet']);
            $m->setBadge($row['badge']);
            $m->setContenu($row['contenu']);
            $m->setEstParDefaut($row['estParDefaut']);
            $m->setActif(true);
            $m->setCreatedAtValue();
            $m->setUpdatedAt();
            $em->persist($m);
        }
        $em->flush();
    }
}
