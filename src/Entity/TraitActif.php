<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups as Group;

/**
 * Suppression logique des référentiels (paramétrage) : un élément déjà rattaché à un
 * enregistrement n'est jamais supprimé physiquement, il est simplement désactivé.
 */
trait TraitActif
{
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    #[Group(["group1"])]
    private bool $actif = true;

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
