<?php

namespace App\Entity;

use App\Repository\AuditFinancierRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Piste d'audit des données financières : qui a fait quoi, quand, d'où, avant / après.
 * Historique non modifiable (lecture seule pour Doctrine + RegistreImmuableListener).
 */
#[ORM\Entity(repositoryClass: AuditFinancierRepository::class, readOnly: true)]
#[ORM\Table(name: 'audit_financier')]
#[ORM\Index(name: 'idx_audit_financier_date', columns: ['created_at'])]
class AuditFinancier
{
    public const ACTIONS = [
        'CREATION' => 'Création',
        'VALIDATION' => 'Validation',
        'EXECUTION' => 'Exécution',
        'CONFIRMATION' => 'Confirmation',
        'ANNULATION' => 'Annulation',
        'IMPORT' => 'Import',
        'RAPPROCHEMENT' => 'Rapprochement',
        'CLOTURE' => 'Clôture',
        'EXPORT' => 'Export',
        'REVERIFICATION' => 'Revérification',
        'REPRISE' => 'Reprise',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private string $utilisateur;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $role = null;

    #[ORM\Column(length: 30)]
    private string $action;

    #[ORM\Column(length: 255)]
    private string $objet;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $avant = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $apres = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $adresseIp = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $utilisateur, ?string $role, string $action, string $objet, ?string $avant, ?string $apres, ?string $ip)
    {
        $this->utilisateur = mb_substr($utilisateur, 0, 150);
        $this->role = $role;
        $this->action = $action;
        $this->objet = mb_substr($objet, 0, 255);
        $this->avant = $avant;
        $this->apres = $apres;
        $this->adresseIp = $ip;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUtilisateur(): string { return $this->utilisateur; }
    public function getRole(): ?string { return $this->role; }
    public function getAction(): string { return $this->action; }
    public function getObjet(): string { return $this->objet; }
    public function getAvant(): ?string { return $this->avant; }
    public function getApres(): ?string { return $this->apres; }
    public function getAdresseIp(): ?string { return $this->adresseIp; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
