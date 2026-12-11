<?php

namespace App\Entity;

use App\Repository\PieceFinanciereRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Pièce justificative d'un mouvement financier (ordre de virement, preuve de transfert,
 * avis de crédit, relevé marchand…). Stockée en base, hors du dossier public : elle n'est
 * servie qu'aux comptes autorisés et suit la sauvegarde quotidienne de la base.
 */
#[ORM\Entity(repositoryClass: PieceFinanciereRepository::class, readOnly: true)]
#[ORM\Table(name: 'piece_financiere')]
class PieceFinanciere
{
    public const TAILLE_MAX = 8 * 1024 * 1024;
    public const TYPES_MIME = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $nomFichier;

    #[ORM\Column(length: 100)]
    private string $typeMime;

    #[ORM\Column]
    private int $taille;

    #[ORM\Column(length: 64)]
    private string $empreinte;

    /** @var resource|string */
    #[ORM\Column(type: Types::BLOB)]
    private $contenu;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $deposeParNom = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $nomFichier, string $typeMime, string $contenu, ?string $deposeParNom)
    {
        $this->nomFichier = mb_substr($nomFichier, 0, 255);
        $this->typeMime = $typeMime;
        $this->taille = strlen($contenu);
        $this->empreinte = hash('sha256', $contenu);
        $this->contenu = $contenu;
        $this->deposeParNom = $deposeParNom;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getNomFichier(): string { return $this->nomFichier; }
    public function getTypeMime(): string { return $this->typeMime; }
    public function getTaille(): int { return $this->taille; }
    public function getEmpreinte(): string { return $this->empreinte; }
    public function getDeposeParNom(): ?string { return $this->deposeParNom; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getContenu(): string
    {
        if (is_resource($this->contenu)) {
            rewind($this->contenu);
            return (string) stream_get_contents($this->contenu);
        }
        return (string) $this->contenu;
    }
}
