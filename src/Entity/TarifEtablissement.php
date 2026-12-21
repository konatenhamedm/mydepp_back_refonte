<?php

namespace App\Entity;

use App\Repository\TarifEtablissementRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Tarif d'inscription / de renouvellement d'un établissement pour un couple
 * (niveau d'intervention, nature d'établissement).
 *
 * Un couple présent ici = ce niveau est proposé pour cette nature, à ce prix.
 * Sans tarif pour le couple, on retombe sur le montant du niveau d'intervention.
 */
#[ORM\Entity(repositoryClass: TarifEtablissementRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_tarif_niveau_nature', columns: ['niveau_intervention_id', 'nature_etablissement_id'])]
class TarifEtablissement
{
    use TraitEntity;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(["group1"])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: NiveauIntervention::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups(["group1"])]
    private ?NiveauIntervention $niveauIntervention = null;

    #[ORM\ManyToOne(targetEntity: NatureEtablissement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups(["group1"])]
    private ?NatureEtablissement $natureEtablissement = null;

    #[ORM\Column(length: 255)]
    #[Groups(["group1"])]
    private ?string $montant = '0';

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(["group1"])]
    private ?string $montantRenouvellement = null;

    public function getId(): ?int { return $this->id; }

    public function getNiveauIntervention(): ?NiveauIntervention { return $this->niveauIntervention; }
    public function setNiveauIntervention(?NiveauIntervention $v): static { $this->niveauIntervention = $v; return $this; }

    public function getNatureEtablissement(): ?NatureEtablissement { return $this->natureEtablissement; }
    public function setNatureEtablissement(?NatureEtablissement $v): static { $this->natureEtablissement = $v; return $this; }

    public function getMontant(): ?string { return $this->montant; }
    public function setMontant(string $v): static { $this->montant = $v; return $this; }

    public function getMontantRenouvellement(): ?string { return $this->montantRenouvellement; }
    public function setMontantRenouvellement(?string $v): static { $this->montantRenouvellement = $v; return $this; }
}
