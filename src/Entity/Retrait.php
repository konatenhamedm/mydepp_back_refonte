<?php

namespace App\Entity;

use App\Repository\RetraitRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups as Group;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: RetraitRepository::class)]
#[ORM\HasLifecycleCallbacks]
class Retrait
{
    use TraitEntity;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Group(["group1"])]
    private ?int $id = null;

    // Utilisateur (comptable/admin) ayant fait la demande — conservé pour traçabilité,
    // pas exposé via la sérialisation (cf. demandePar, snapshot lisible du nom).
    #[ORM\ManyToOne]
    private ?User $user = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: "Le montant est obligatoire")]
    #[Group(["group1"])]
    private ?string $montant = null;

    // Numéro (mobile money) vers lequel le retrait doit être envoyé
    #[ORM\Column(length: 50)]
    #[Assert\NotBlank(message: "Le numéro est obligatoire")]
    #[Group(["group1"])]
    private ?string $telephone = null;

    // Nom du demandeur, capturé au moment de la demande (reste lisible même si
    // le compte utilisateur est ensuite modifié/supprimé).
    #[ORM\Column(length: 255, nullable: true)]
    #[Group(["group1"])]
    private ?string $demandePar = null;

    // Cycle de vie : "en_attente" (défaut) -> "valide" (décaissée) ou "annule",
    // les deux étant des décisions définitives d'un super admin.
    #[ORM\Column(length: 20, options: ["default" => "en_attente"])]
    #[Group(["group1"])]
    private string $statut = 'en_attente';

    // Nom du super admin ayant validé OU annulé la demande, snapshot comme demandePar.
    #[ORM\Column(length: 255, nullable: true)]
    #[Group(["group1"])]
    private ?string $traiteParNom = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Group(["group1"])]
    private ?\DateTimeImmutable $traiteAt = null;

    // Motif renseigné par le super admin en cas d'annulation (optionnel).
    #[ORM\Column(type: 'text', nullable: true)]
    #[Group(["group1"])]
    private ?string $motifAnnulation = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getMontant(): ?string
    {
        return $this->montant;
    }

    public function setMontant(string $montant): static
    {
        $this->montant = $montant;

        return $this;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(string $telephone): static
    {
        $this->telephone = $telephone;

        return $this;
    }

    public function getDemandePar(): ?string
    {
        return $this->demandePar;
    }

    public function setDemandePar(?string $demandePar): static
    {
        $this->demandePar = $demandePar;

        return $this;
    }

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getTraiteParNom(): ?string
    {
        return $this->traiteParNom;
    }

    public function setTraiteParNom(?string $traiteParNom): static
    {
        $this->traiteParNom = $traiteParNom;

        return $this;
    }

    public function getTraiteAt(): ?\DateTimeImmutable
    {
        return $this->traiteAt;
    }

    public function setTraiteAt(?\DateTimeImmutable $traiteAt): static
    {
        $this->traiteAt = $traiteAt;

        return $this;
    }

    public function getMotifAnnulation(): ?string
    {
        return $this->motifAnnulation;
    }

    public function setMotifAnnulation(?string $motifAnnulation): static
    {
        $this->motifAnnulation = $motifAnnulation;

        return $this;
    }

    // ── Cycle complet du reversement (espace DAF) ───────────────────────────
    // en_attente (demandé) → valide (validé) → execute (le solde baisse) → recu
    // (confirmé par le DAF) ; « rapproché » se lit sur le relevé importé.
    // annule : avant exécution, simple annulation ; après exécution, une
    // contre-passation est écrite dans le registre.

    public const STATUT_DEMANDE = 'en_attente';
    public const STATUT_VALIDE = 'valide';
    public const STATUT_EXECUTE = 'execute';
    public const STATUT_RECU = 'recu';
    public const STATUT_ANNULE = 'annule';

    public const MODE_VIREMENT = 'VIREMENT';
    public const MODE_MOBILE_MONEY = 'MOBILE_MONEY';

    #[ORM\Column(length: 20, options: ['default' => 'MOBILE_MONEY'])]
    #[Group(["group1"])]
    private string $mode = self::MODE_MOBILE_MONEY;

    // MTN_MOMO, MOOV_MONEY ou VIREMENT
    #[ORM\Column(length: 20, nullable: true)]
    #[Group(["group1"])]
    private ?string $canal = null;

    // RIB du compte bancaire DEPPS ou numéro marchand
    #[ORM\Column(length: 255, nullable: true)]
    #[Group(["group1"])]
    private ?string $beneficiaire = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Group(["group1"])]
    private ?string $motif = null;

    // Compte de collecte d'où sort l'argent
    #[ORM\Column(length: 20, options: ['default' => 'MTN_MOMO'])]
    #[Group(["group1"])]
    private string $compteSource = 'MTN_MOMO';

    #[ORM\Column(length: 150, nullable: true)]
    #[Group(["group1"])]
    private ?string $valideParNom = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Group(["group1"])]
    private ?\DateTimeImmutable $valideAt = null;

    #[ORM\Column(length: 150, nullable: true)]
    #[Group(["group1"])]
    private ?string $executeParNom = null;

    // Date d'exécution du virement / transfert : le solde baisse à cette date.
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Group(["group1"])]
    private ?\DateTimeImmutable $executeAt = null;

    #[ORM\Column(length: 120, nullable: true)]
    #[Group(["group1"])]
    private ?string $referenceExecution = null;

    // Ordre de virement / preuve de transfert
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'piece_execution_id', nullable: true, onDelete: 'RESTRICT')]
    private ?PieceFinanciere $pieceExecution = null;

    #[ORM\Column(length: 150, nullable: true)]
    #[Group(["group1"])]
    private ?string $recuParNom = null;

    // Date de crédit sur le compte DEPPS
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Group(["group1"])]
    private ?\DateTimeImmutable $recuAt = null;

    // Avis de crédit / relevé marchand
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'piece_reception_id', nullable: true, onDelete: 'RESTRICT')]
    private ?PieceFinanciere $pieceReception = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Group(["group1"])]
    private ?\DateTimeImmutable $annuleAt = null;

    public function numero(): string
    {
        return sprintf('REV-%03d', (int) $this->id);
    }

    public function getMode(): string { return $this->mode; }
    public function setMode(string $mode): static { $this->mode = $mode; return $this; }
    public function getCanal(): ?string { return $this->canal; }
    public function setCanal(?string $canal): static { $this->canal = $canal; return $this; }
    public function getBeneficiaire(): ?string { return $this->beneficiaire; }
    public function setBeneficiaire(?string $beneficiaire): static { $this->beneficiaire = $beneficiaire; return $this; }
    public function getMotif(): ?string { return $this->motif; }
    public function setMotif(?string $motif): static { $this->motif = $motif; return $this; }
    public function getCompteSource(): string { return $this->compteSource; }
    public function setCompteSource(string $compteSource): static { $this->compteSource = $compteSource; return $this; }
    public function getValideParNom(): ?string { return $this->valideParNom; }
    public function setValideParNom(?string $nom): static { $this->valideParNom = $nom; return $this; }
    public function getValideAt(): ?\DateTimeImmutable { return $this->valideAt; }
    public function setValideAt(?\DateTimeImmutable $at): static { $this->valideAt = $at; return $this; }
    public function getExecuteParNom(): ?string { return $this->executeParNom; }
    public function setExecuteParNom(?string $nom): static { $this->executeParNom = $nom; return $this; }
    public function getExecuteAt(): ?\DateTimeImmutable { return $this->executeAt; }
    public function setExecuteAt(?\DateTimeImmutable $at): static { $this->executeAt = $at; return $this; }
    public function getReferenceExecution(): ?string { return $this->referenceExecution; }
    public function setReferenceExecution(?string $ref): static { $this->referenceExecution = $ref; return $this; }
    public function getPieceExecution(): ?PieceFinanciere { return $this->pieceExecution; }
    public function setPieceExecution(?PieceFinanciere $piece): static { $this->pieceExecution = $piece; return $this; }
    public function getRecuParNom(): ?string { return $this->recuParNom; }
    public function setRecuParNom(?string $nom): static { $this->recuParNom = $nom; return $this; }
    public function getRecuAt(): ?\DateTimeImmutable { return $this->recuAt; }
    public function setRecuAt(?\DateTimeImmutable $at): static { $this->recuAt = $at; return $this; }
    public function getPieceReception(): ?PieceFinanciere { return $this->pieceReception; }
    public function setPieceReception(?PieceFinanciere $piece): static { $this->pieceReception = $piece; return $this; }
    public function getAnnuleAt(): ?\DateTimeImmutable { return $this->annuleAt; }
    public function setAnnuleAt(?\DateTimeImmutable $at): static { $this->annuleAt = $at; return $this; }

    #[Group(["group1"])]
    public function getNumero(): string { return $this->numero(); }

    #[Group(["group1"])]
    public function getPieceExecutionJointe(): bool { return $this->pieceExecution !== null; }

    #[Group(["group1"])]
    public function getPieceReceptionJointe(): bool { return $this->pieceReception !== null; }
}
