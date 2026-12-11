<?php

namespace App\Entity;

use App\Repository\ReleveImportRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Relevé (opérateur mobile money ou banque) importé par le DAF pour un compte et un mois.
 * Un seul relevé actif par compte et par mois : un nouvel import remplace le précédent
 * tant que le mois n'est pas clôturé.
 */
#[ORM\Entity(repositoryClass: ReleveImportRepository::class)]
#[ORM\Table(name: 'releve_import')]
#[ORM\UniqueConstraint(name: 'uniq_releve_compte_mois', columns: ['compte', 'mois'])]
class ReleveImport
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $compte;

    // AAAA-MM
    #[ORM\Column(length: 7)]
    private string $mois;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $nomFichier = null;

    // Solde de clôture lu sur le relevé (dernière ligne) ou saisi par le DAF
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $soldeReleve = null;

    #[ORM\Column]
    private int $nombreLignes = 0;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $importeParNom = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $importeAt;

    public function __construct(string $compte, string $mois)
    {
        $this->compte = $compte;
        $this->mois = $mois;
        $this->importeAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCompte(): string { return $this->compte; }
    public function getMois(): string { return $this->mois; }
    public function getNomFichier(): ?string { return $this->nomFichier; }
    public function setNomFichier(?string $nom): static { $this->nomFichier = $nom; return $this; }
    public function getSoldeReleve(): ?int { return $this->soldeReleve === null ? null : (int) $this->soldeReleve; }
    public function setSoldeReleve(?int $solde): static { $this->soldeReleve = $solde === null ? null : (string) $solde; return $this; }
    public function getNombreLignes(): int { return $this->nombreLignes; }
    public function setNombreLignes(int $n): static { $this->nombreLignes = $n; return $this; }
    public function getImporteParNom(): ?string { return $this->importeParNom; }
    public function setImporteParNom(?string $nom): static { $this->importeParNom = $nom; return $this; }
    public function getImporteAt(): \DateTimeImmutable { return $this->importeAt; }
    public function setImporteAt(\DateTimeImmutable $at): static { $this->importeAt = $at; return $this; }
}
