<?php

namespace App\Entity;

use App\Repository\MouvementFinancierRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Registre unique des mouvements (grand livre) du compte de collecte E-DEPPS.
 *
 * Chaque entrée (encaissement) et chaque sortie (frais, reversement) est une ligne.
 * Tous les chiffres de l'espace DAF sont calculés à partir de ce registre.
 * Une ligne n'est jamais modifiée ni supprimée (cf. RegistreImmuableListener) :
 * toute correction passe par une écriture d'ajustement ou de contre-passation.
 */
#[ORM\Entity(repositoryClass: MouvementFinancierRepository::class, readOnly: true)]
#[ORM\Table(name: 'mouvement_financier')]
#[ORM\UniqueConstraint(name: 'uniq_mouvement_reference', columns: ['reference'])]
#[ORM\UniqueConstraint(name: 'uniq_mouvement_transaction_type', columns: ['transaction_id', 'type'])]
#[ORM\UniqueConstraint(name: 'uniq_mouvement_retrait_type', columns: ['retrait_id', 'type'])]
#[ORM\Index(name: 'idx_mouvement_date', columns: ['date_mouvement'])]
class MouvementFinancier
{
    public const TYPE_ENCAISSEMENT = 'ENCAISSEMENT';
    public const TYPE_FRAIS = 'FRAIS';
    public const TYPE_REVERSEMENT = 'REVERSEMENT';
    public const TYPE_REMBOURSEMENT = 'REMBOURSEMENT';
    public const TYPE_AJUSTEMENT = 'AJUSTEMENT';

    public const TYPES = [
        self::TYPE_ENCAISSEMENT => ['prefixe' => 'ENC', 'libelle' => 'Encaissement'],
        self::TYPE_FRAIS => ['prefixe' => 'FRA', 'libelle' => 'Frais'],
        self::TYPE_REVERSEMENT => ['prefixe' => 'REV', 'libelle' => 'Reversement'],
        self::TYPE_REMBOURSEMENT => ['prefixe' => 'REM', 'libelle' => 'Remboursement'],
        self::TYPE_AJUSTEMENT => ['prefixe' => 'AJU', 'libelle' => 'Ajustement'],
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // ENC-00042, FRA-00042, REV-003, AJU-REV003…
    #[ORM\Column(length: 30)]
    private string $reference;

    #[ORM\Column(length: 20)]
    private string $type;

    // +1 = entrée, -1 = sortie
    #[ORM\Column(type: Types::SMALLINT)]
    private int $sens;

    // Francs CFA, entier, toujours positif : le sens porte le signe.
    #[ORM\Column(type: Types::BIGINT)]
    private string $montant;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateMouvement;

    // Compte touché par le mouvement (compte de collecte MTN MoMo, Moov Money…)
    #[ORM\Column(length: 20)]
    private string $compte;

    // Canal du mouvement : MTN_MOMO, MOOV_MONEY, VIREMENT…
    #[ORM\Column(length: 20)]
    private string $canal;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $referenceOperateur = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $acte = null;

    #[ORM\Column(length: 255)]
    private string $libelle;

    // Instantané du payeur, figé au moment de l'enregistrement.
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $payeur = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $payeurTelephone = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $typePayeur = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $region = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'transaction_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Transaction $transaction = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'retrait_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Retrait $retrait = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $motif = null;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $creeParNom = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function getId(): ?int { return $this->id; }
    public function getReference(): string { return $this->reference; }
    public function getType(): string { return $this->type; }
    public function getSens(): int { return $this->sens; }
    public function getMontant(): int { return (int) $this->montant; }
    public function getMontantSigne(): int { return $this->sens * (int) $this->montant; }
    public function getDateMouvement(): \DateTimeImmutable { return $this->dateMouvement; }
    public function getCompte(): string { return $this->compte; }
    public function getCanal(): string { return $this->canal; }
    public function getReferenceOperateur(): ?string { return $this->referenceOperateur; }
    public function getActe(): ?string { return $this->acte; }
    public function getLibelle(): string { return $this->libelle; }
    public function getPayeur(): ?string { return $this->payeur; }
    public function getPayeurTelephone(): ?string { return $this->payeurTelephone; }
    public function getTypePayeur(): ?string { return $this->typePayeur; }
    public function getRegion(): ?string { return $this->region; }
    public function getTransaction(): ?Transaction { return $this->transaction; }
    public function getRetrait(): ?Retrait { return $this->retrait; }
    public function getMotif(): ?string { return $this->motif; }
    public function getCreeParNom(): ?string { return $this->creeParNom; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
