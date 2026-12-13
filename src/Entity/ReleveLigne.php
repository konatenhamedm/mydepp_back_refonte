<?php

namespace App\Entity;

use App\Repository\ReleveLigneRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ligne d'un relevé importé, éventuellement rapprochée d'un mouvement du registre.
 */
#[ORM\Entity(repositoryClass: ReleveLigneRepository::class)]
#[ORM\Table(name: 'releve_ligne')]
#[ORM\Index(name: 'idx_releve_ligne_reference', columns: ['reference'])]
class ReleveLigne
{
    public const RAPPROCHEMENT_REFERENCE = 'REFERENCE';
    public const RAPPROCHEMENT_MONTANT_DATE = 'MONTANT_DATE';
    public const RAPPROCHEMENT_MANUEL = 'MANUEL';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'releve_id', nullable: false, onDelete: 'CASCADE')]
    private ReleveImport $releve;

    #[ORM\Column]
    private int $rang;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateOperation;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $libelle = null;

    // Signé : positif = crédit, négatif = débit
    #[ORM\Column(type: Types::BIGINT)]
    private string $montant;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $solde = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'mouvement_id', nullable: true, onDelete: 'RESTRICT')]
    private ?MouvementFinancier $mouvement = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $modeRapprochement = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $commentaire = null;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $rapprocheParNom = null;

    public function __construct(ReleveImport $releve, int $rang, \DateTimeImmutable $date, int $montant)
    {
        $this->releve = $releve;
        $this->rang = $rang;
        $this->dateOperation = $date;
        $this->montant = (string) $montant;
    }

    public function getId(): ?int { return $this->id; }
    public function getReleve(): ReleveImport { return $this->releve; }
    public function getRang(): int { return $this->rang; }
    public function getDateOperation(): \DateTimeImmutable { return $this->dateOperation; }
    public function getReference(): ?string { return $this->reference; }
    public function setReference(?string $ref): static { $this->reference = $ref; return $this; }
    public function getLibelle(): ?string { return $this->libelle; }
    public function setLibelle(?string $libelle): static { $this->libelle = $libelle; return $this; }
    public function getMontant(): int { return (int) $this->montant; }
    public function getSolde(): ?int { return $this->solde === null ? null : (int) $this->solde; }
    public function setSolde(?int $solde): static { $this->solde = $solde === null ? null : (string) $solde; return $this; }
    public function getMouvement(): ?MouvementFinancier { return $this->mouvement; }
    public function getModeRapprochement(): ?string { return $this->modeRapprochement; }
    public function getCommentaire(): ?string { return $this->commentaire; }
    public function getRapprocheParNom(): ?string { return $this->rapprocheParNom; }

    public function rapprocher(?MouvementFinancier $mouvement, ?string $mode, ?string $commentaire = null, ?string $par = null): static
    {
        $this->mouvement = $mouvement;
        $this->modeRapprochement = $mode;
        $this->commentaire = $commentaire;
        $this->rapprocheParNom = $par;
        return $this;
    }
}
