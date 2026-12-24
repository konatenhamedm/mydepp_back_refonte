<?php

namespace App\Service;

use App\Entity\AdminDocument;
use App\Entity\CertificationQualite;
use App\Entity\Civilite;
use App\Entity\CodeGenerateur;
use App\Entity\Commune;
use App\Entity\Destinateur;
use App\Entity\Direction;
use App\Entity\District;
use App\Entity\Genre;
use App\Entity\LibelleGroupe;
use App\Entity\LieuDiplome;
use App\Entity\NatureEtablissement;
use App\Entity\NiveauFormation;
use App\Entity\NiveauIntervention;
use App\Entity\Ordre;
use App\Entity\OrganismeEnregistrement;
use App\Entity\Pays;
use App\Entity\Profession;
use App\Entity\RacineSequence;
use App\Entity\Region;
use App\Entity\ResponsabiliteMedicolegale;
use App\Entity\Service;
use App\Entity\SituationProfessionnelle;
use App\Entity\Specialite;
use App\Entity\StatusPro;
use App\Entity\StatutJuridique;
use App\Entity\TypeAutreDocument;
use App\Entity\TypeDemandeEtablissement;
use App\Entity\TypeDiplome;
use App\Entity\TypeDocument;
use App\Entity\TypeEtablissement;
use App\Entity\TypeOrganisation;
use App\Entity\TypePersonne;
use App\Entity\TypeProfession;
use App\Entity\Ville;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Suppression intelligente des référentiels (paramétrage) :
 *  - élément rattaché à au moins un enregistrement en base → suppression LOGIQUE (désactivation) ;
 *  - élément jamais utilisé → suppression DÉFINITIVE.
 */
class ReferentielService
{
    /** Clé d'URL (/api/referentiel/{type}/{id}) => classe de l'entité. */
    public const TYPES = [
        'adminDocument' => AdminDocument::class,
        'certificationQualite' => CertificationQualite::class,
        'civilite' => Civilite::class,
        'codeGenerateur' => CodeGenerateur::class,
        'commune' => Commune::class,
        'destinateur' => Destinateur::class,
        'direction' => Direction::class,
        'district' => District::class,
        'genre' => Genre::class,
        'libelleGroupe' => LibelleGroupe::class,
        'lieuDiplome' => LieuDiplome::class,
        'natureEtablissement' => NatureEtablissement::class,
        'niveauFormation' => NiveauFormation::class,
        'niveauIntervention' => NiveauIntervention::class,
        'ordre' => Ordre::class,
        'organismeEnregistrement' => OrganismeEnregistrement::class,
        'pays' => Pays::class,
        'profession' => Profession::class,
        'racineSequence' => RacineSequence::class,
        'region' => Region::class,
        'responsabiliteMedicolegale' => ResponsabiliteMedicolegale::class,
        'service' => Service::class,
        'situationProfessionnelle' => SituationProfessionnelle::class,
        'specialite' => Specialite::class,
        'statusPro' => StatusPro::class,
        'statutJuridique' => StatutJuridique::class,
        'typeAutreDocument' => TypeAutreDocument::class,
        'typeDemandeEtablissement' => TypeDemandeEtablissement::class,
        'typeDiplome' => TypeDiplome::class,
        'typeDocument' => TypeDocument::class,
        'typeEtablissement' => TypeEtablissement::class,
        'typeOrganisation' => TypeOrganisation::class,
        'typePersonne' => TypePersonne::class,
        'typeProfession' => TypeProfession::class,
        'ville' => Ville::class,
    ];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(string $type, int $id): ?object
    {
        $classe = self::TYPES[$type] ?? null;

        return $classe ? $this->em->find($classe, $id) : null;
    }

    /** Nombre (au moins 1 si utilisé) d'enregistrements qui pointent vers l'élément. */
    public function compterRattachements(object $element): int
    {
        $classe = $element::class;
        $total = 0;

        /** @var ClassMetadata $meta */
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $meta) {
            foreach ($meta->getAssociationMappings() as $nom => $mapping) {
                if (!$mapping->isOwningSide() || !is_a($classe, $mapping->targetEntity, true)) {
                    continue;
                }
                // Les associations héritées sont déjà vues sur la classe qui les déclare.
                if (!empty($mapping->inherited)) {
                    continue;
                }
                $total += $this->compter($meta, $nom, $mapping->isToMany(), $element);
                if ($total > 0) {
                    return $total;
                }
            }
        }

        return $total;
    }

    private function compter(ClassMetadata $meta, string $champ, bool $multiple, object $element): int
    {
        if ($meta->isMappedSuperclass) {
            return 0;
        }

        $dql = $multiple
            ? sprintf('SELECT COUNT(x) FROM %s x WHERE :e MEMBER OF x.%s', $meta->getName(), $champ)
            : sprintf('SELECT COUNT(x) FROM %s x WHERE x.%s = :e', $meta->getName(), $champ);

        try {
            return (int) $this->em->createQuery($dql)->setParameter('e', $element)->getSingleScalarResult();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{mode: string, rattachements: int, message: string}
     */
    public function supprimer(object $element, string $libelleType = 'Élément'): array
    {
        $rattachements = $this->compterRattachements($element);

        if ($rattachements === 0) {
            try {
                $this->em->remove($element);
                $this->em->flush();

                return ['mode' => 'supprime', 'rattachements' => 0, 'message' => 'Élément supprimé définitivement (aucun enregistrement ne l\'utilise).'];
            } catch (\Throwable) {
                // Une contrainte de base que le mapping ne connaît pas : on bascule en suppression logique.
                return $this->desactiverParSql($element);
            }
        }

        $element->setActif(false);
        $this->em->flush();

        return [
            'mode' => 'desactive',
            'rattachements' => $rattachements,
            'message' => 'Élément désactivé et non supprimé : il est déjà utilisé par des enregistrements. Il n\'apparaîtra plus dans les listes de choix.',
        ];
    }

    public function changerEtat(object $element, bool $actif): void
    {
        $element->setActif($actif);
        $this->em->flush();
    }

    private function desactiverParSql(object $element): array
    {
        $table = $this->em->getClassMetadata($element::class)->getTableName();
        $id = $element->getId();
        $connexion = $this->em->getConnection();
        $connexion->executeStatement(sprintf('UPDATE `%s` SET actif = 0 WHERE id = ?', $table), [$id]);

        return [
            'mode' => 'desactive',
            'rattachements' => 1,
            'message' => 'Élément désactivé et non supprimé : il est déjà utilisé par des enregistrements.',
        ];
    }
}
