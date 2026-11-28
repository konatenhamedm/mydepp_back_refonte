<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ModeleMessageRetraitRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups as Group;

#[ORM\Entity(repositoryClass: ModeleMessageRetraitRepository::class)]
#[ORM\Table(name: 'modele_message_retrait')]
#[ORM\HasLifecycleCallbacks]
class ModeleMessageRetrait
{
    use TraitEntity;

    public const TYPE_CARTE_PRETE = 'carte_prete';
    public const TYPE_DOSSIER_INCOMPLET = 'dossier_incomplet';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Group(['group1', 'group_pro'])]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    #[Group(['group1', 'group_pro'])]
    private string $titre = '';

    /** 'carte_prete' | 'dossier_incomplet' */
    #[ORM\Column(length: 50)]
    #[Group(['group1', 'group_pro'])]
    private string $type = self::TYPE_CARTE_PRETE;

    #[ORM\Column(length: 255)]
    #[Group(['group1', 'group_pro'])]
    private string $sujet = '';

    #[ORM\Column(length: 100, nullable: true)]
    #[Group(['group1', 'group_pro'])]
    private ?string $badge = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Group(['group1', 'group_pro'])]
    private string $contenu = '';

    #[ORM\Column(options: ['default' => false])]
    #[Group(['group1', 'group_pro'])]
    private bool $estParDefaut = false;

    #[ORM\Column(options: ['default' => true])]
    #[Group(['group1', 'group_pro'])]
    private bool $actif = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitre(): string
    {
        return $this->titre;
    }

    public function setTitre(string $titre): static
    {
        $this->titre = $titre;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getSujet(): string
    {
        return $this->sujet;
    }

    public function setSujet(string $sujet): static
    {
        $this->sujet = $sujet;

        return $this;
    }

    public function getBadge(): ?string
    {
        return $this->badge;
    }

    public function setBadge(?string $badge): static
    {
        $this->badge = $badge;

        return $this;
    }

    public function getContenu(): string
    {
        return $this->contenu;
    }

    public function setContenu(string $contenu): static
    {
        $this->contenu = $contenu;

        return $this;
    }

    public function isEstParDefaut(): bool
    {
        return $this->estParDefaut;
    }

    public function setEstParDefaut(bool $estParDefaut): static
    {
        $this->estParDefaut = $estParDefaut;

        return $this;
    }

    public function isActif(): bool
    {
        return $this->actif;
    }

    public function setActif(bool $actif): static
    {
        $this->actif = $actif;

        return $this;
    }
}
