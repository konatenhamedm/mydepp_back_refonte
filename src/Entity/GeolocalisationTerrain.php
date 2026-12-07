<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\GeolocalisationTerrainRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Journal des géolocalisations relevées sur le terrain pour un établissement déjà en base :
 * qui (agent), quand, où (GPS) et photos jointes.
 */
#[ORM\Entity(repositoryClass: GeolocalisationTerrainRepository::class)]
#[ORM\Table(name: 'geolocalisation_terrain')]
#[ORM\Index(name: 'IDX_GT_TYPE_TERRAIN', columns: ['type_terrain'])]
class GeolocalisationTerrain
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Etablissement $etablissement = null;

    #[ORM\Column(length: 150)]
    private string $agentNom = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 7)]
    private string $latitude = '0';

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 7)]
    private string $longitude = '0';

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    private ?float $precisionMetres = null;

    /** Type de mission (App\Enum\TypeTerrain) ; null pour les relevés antérieurs au 07/12/2026. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $typeTerrain = null;

    #[ORM\ManyToOne(cascade: ['persist'], fetch: 'EAGER')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Fichier $photoFacade = null;

    #[ORM\ManyToOne(cascade: ['persist'], fetch: 'EAGER')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Fichier $photoInterieur1 = null;

    #[ORM\ManyToOne(cascade: ['persist'], fetch: 'EAGER')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Fichier $photoInterieur2 = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getEtablissement(): ?Etablissement { return $this->etablissement; }
    public function setEtablissement(Etablissement $e): static { $this->etablissement = $e; return $this; }

    public function getAgentNom(): string { return $this->agentNom; }
    public function setAgentNom(string $agentNom): static { $this->agentNom = $agentNom; return $this; }

    public function getLatitude(): string { return $this->latitude; }
    public function setLatitude(string $latitude): static { $this->latitude = $latitude; return $this; }

    public function getLongitude(): string { return $this->longitude; }
    public function setLongitude(string $longitude): static { $this->longitude = $longitude; return $this; }

    public function getPrecisionMetres(): ?float { return $this->precisionMetres; }
    public function setPrecisionMetres(?float $p): static { $this->precisionMetres = $p; return $this; }

    public function getTypeTerrain(): ?string { return $this->typeTerrain; }
    public function setTypeTerrain(?string $typeTerrain): static { $this->typeTerrain = $typeTerrain; return $this; }

    public function getPhotoFacade(): ?Fichier { return $this->photoFacade; }
    public function setPhotoFacade(?Fichier $f): static { $this->photoFacade = $f; return $this; }

    public function getPhotoInterieur1(): ?Fichier { return $this->photoInterieur1; }
    public function setPhotoInterieur1(?Fichier $f): static { $this->photoInterieur1 = $f; return $this; }

    public function getPhotoInterieur2(): ?Fichier { return $this->photoInterieur2; }
    public function setPhotoInterieur2(?Fichier $f): static { $this->photoInterieur2 = $f; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
