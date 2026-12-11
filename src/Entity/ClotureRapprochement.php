<?php

namespace App\Entity;

use App\Repository\ClotureRapprochementRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Clôture mensuelle d'un rapprochement, validée par le DAF. Une fois créée, le mois est
 * verrouillé pour ce compte (plus d'import ni de rapprochement manuel) et la ligne ne se
 * modifie plus : l'état PDF est régénéré à l'identique à partir de l'instantané stocké.
 */
#[ORM\Entity(repositoryClass: ClotureRapprochementRepository::class, readOnly: true)]
#[ORM\Table(name: 'cloture_rapprochement')]
#[ORM\UniqueConstraint(name: 'uniq_cloture_compte_mois', columns: ['compte', 'mois'])]
class ClotureRapprochement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $compte;

    #[ORM\Column(length: 7)]
    private string $mois;

    #[ORM\Column(type: Types::BIGINT)]
    private string $soldePlateforme;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $soldeReleve = null;

    #[ORM\Column(type: Types::BIGINT)]
    private string $ecart;

    #[ORM\Column(length: 150)]
    private string $valideParNom;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $valideAt;

    // Instantané complet (lignes, suspens, totaux) pour régénérer l'état PDF
    #[ORM\Column(type: Types::JSON)]
    private array $details = [];

    public function __construct(string $compte, string $mois, int $soldePlateforme, ?int $soldeReleve, string $valideParNom, array $details)
    {
        $this->compte = $compte;
        $this->mois = $mois;
        $this->soldePlateforme = (string) $soldePlateforme;
        $this->soldeReleve = $soldeReleve === null ? null : (string) $soldeReleve;
        $this->ecart = (string) ($soldeReleve === null ? 0 : $soldePlateforme - $soldeReleve);
        $this->valideParNom = $valideParNom;
        $this->valideAt = new \DateTimeImmutable();
        $this->details = $details;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompte(): string { return $this->compte; }
    public function getMois(): string { return $this->mois; }
    public function getSoldePlateforme(): int { return (int) $this->soldePlateforme; }
    public function getSoldeReleve(): ?int { return $this->soldeReleve === null ? null : (int) $this->soldeReleve; }
    public function getEcart(): int { return (int) $this->ecart; }
    public function getValideParNom(): string { return $this->valideParNom; }
    public function getValideAt(): \DateTimeImmutable { return $this->valideAt; }
    public function getDetails(): array { return $this->details; }
}
