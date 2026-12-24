<?php

namespace App\EventListener;

use App\Entity\TraitActif;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Les libellés des référentiels (paramétrage) sont toujours enregistrés en MAJUSCULES,
 * pour qu'ils s'affichent de façon homogène partout (listes, filtres, documents).
 */
#[AsDoctrineListener(event: Events::prePersist)]
#[AsDoctrineListener(event: Events::preUpdate)]
class LibelleMajusculesListener
{
    public function prePersist(PrePersistEventArgs $args): void
    {
        $objet = $args->getObject();
        if (!$this->concerne($objet)) {
            return;
        }
        $libelle = $objet->getLibelle();
        if (is_string($libelle)) {
            $objet->setLibelle($this->normaliser($libelle));
        }
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $objet = $args->getObject();
        if (!$this->concerne($objet) || !$args->hasChangedField('libelle')) {
            return;
        }
        $libelle = $args->getNewValue('libelle');
        if (is_string($libelle)) {
            $args->setNewValue('libelle', $this->normaliser($libelle));
        }
    }

    private function concerne(object $objet): bool
    {
        return in_array(TraitActif::class, class_uses($objet), true)
            && method_exists($objet, 'getLibelle')
            && method_exists($objet, 'setLibelle');
    }

    private function normaliser(string $libelle): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $libelle) ?? $libelle), 'UTF-8');
    }
}
