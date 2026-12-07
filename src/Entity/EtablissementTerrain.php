<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EtablissementTerrainRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups as Group;

/**
 * Établissement relevé sur le terrain par un agent DEPPS et absent de la base officielle.
 * Sert de zone tampon : l'équipe valide puis injecte dans `membre_etablissement`.
 */
#[ORM\Entity(repositoryClass: EtablissementTerrainRepository::class)]
#[ORM\Table(name: 'etablissement_terrain')]
#[ORM\Index(name: 'IDX_ET_TYPE_TERRAIN', columns: ['type_terrain'])]
#[ORM\HasLifecycleCallbacks]
class EtablissementTerrain
{
    use TraitEntity;

    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_INTEGRE = 'integre';
    public const STATUT_REJETE = 'rejete';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Group(['group1'])]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Group(['group1'])]
    private string $nom = '';

    /** Adresse libre : commune, quartier, repères... */
    #[ORM\Column(length: 500)]
    #[Group(['group1'])]
    private string $adresse = '';

    #[ORM\Column(length: 100, nullable: true)]
    #[Group(['group1'])]
    private ?string $commune = null;

    #[ORM\Column(length: 100, nullable: true)]
    #[Group(['group1'])]
    private ?string $quartier = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Group(['group1'])]
    private ?string $whatsapp = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 7, nullable: true)]
    #[Group(['group1'])]
    private ?string $latitude = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 7, nullable: true)]
    #[Group(['group1'])]
    private ?string $longitude = null;

    /** Précision GPS en mètres, telle que rapportée par l'appareil. */
    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Group(['group1'])]
    private ?float $precisionMetres = null;

    /** Type de mission (App\Enum\TypeTerrain) ; null pour les relevés antérieurs au 07/12/2026. */
    #[ORM\Column(length: 40, nullable: true)]
    #[Group(['group1'])]
    private ?string $typeTerrain = null;

    #[ORM\ManyToOne(cascade: ['persist'], fetch: 'EAGER')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Group(['group1'])]
    private ?Fichier $photoFacade = null;

    #[ORM\ManyToOne(cascade: ['persist'], fetch: 'EAGER')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Group(['group1'])]
    private ?Fichier $photoInterieur1 = null;

    #[ORM\ManyToOne(cascade: ['persist'], fetch: 'EAGER')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Group(['group1'])]
    private ?Fichier $photoInterieur2 = null;

    #[ORM\Column(length: 30)]
    #[Group(['group1'])]
    private string $statut = self::STATUT_EN_ATTENTE;

    /** Établissement officiel créé à partir de ce relevé (renseigné à l'intégration). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Etablissement $etablissementIntegre = null;

    /** Nom saisi par l'agent (l'espace est public, sans compte). */
    #[ORM\Column(length: 150, nullable: true)]
    #[Group(['group1'])]
    private ?string $agentNom = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Group(['group1'])]
    private ?string $commentaire = null;

    public function getId(): ?int { return $this->id; }

    public function getNom(): string { return $this->nom; }
    public function setNom(string $nom): static { $this->nom = $nom; return $this; }

    public function getAdresse(): string { return $this->adresse; }
    public function setAdresse(string $adresse): static { $this->adresse = $adresse; return $this; }

    public function getCommune(): ?string { return $this->commune; }
    public function setCommune(?string $commune): static { $this->commune = $commune; return $this; }

    public function getQuartier(): ?string { return $this->quartier; }
    public function setQuartier(?string $quartier): static { $this->quartier = $quartier; return $this; }

    public function getWhatsapp(): ?string { return $this->whatsapp; }
    public function setWhatsapp(?string $whatsapp): static { $this->whatsapp = $whatsapp; return $this; }

    public function getLatitude(): ?string { return $this->latitude; }
    public function setLatitude(?string $latitude): static { $this->latitude = $latitude; return $this; }

    public function getLongitude(): ?string { return $this->longitude; }
    public function setLongitude(?string $longitude): static { $this->longitude = $longitude; return $this; }

    public function getPrecisionMetres(): ?float { return $this->precisionMetres; }
    public function setPrecisionMetres(?float $precisionMetres): static { $this->precisionMetres = $precisionMetres; return $this; }

    public function getTypeTerrain(): ?string { return $this->typeTerrain; }
    public function setTypeTerrain(?string $typeTerrain): static { $this->typeTerrain = $typeTerrain; return $this; }

    public function getPhotoFacade(): ?Fichier { return $this->photoFacade; }
    public function setPhotoFacade(?Fichier $photoFacade): static { $this->photoFacade = $photoFacade; return $this; }

    public function getPhotoInterieur1(): ?Fichier { return $this->photoInterieur1; }
    public function setPhotoInterieur1(?Fichier $photoInterieur1): static { $this->photoInterieur1 = $photoInterieur1; return $this; }

    public function getPhotoInterieur2(): ?Fichier { return $this->photoInterieur2; }
    public function setPhotoInterieur2(?Fichier $photoInterieur2): static { $this->photoInterieur2 = $photoInterieur2; return $this; }

    public function getStatut(): string { return $this->statut; }
    public function setStatut(string $statut): static { $this->statut = $statut; return $this; }

    public function getEtablissementIntegre(): ?Etablissement { return $this->etablissementIntegre; }
    public function setEtablissementIntegre(?Etablissement $etablissementIntegre): static { $this->etablissementIntegre = $etablissementIntegre; return $this; }

    public function getAgentNom(): ?string { return $this->agentNom; }
    public function setAgentNom(?string $agentNom): static { $this->agentNom = $agentNom; return $this; }

    public function getCommentaire(): ?string { return $this->commentaire; }
    public function setCommentaire(?string $commentaire): static { $this->commentaire = $commentaire; return $this; }
}
