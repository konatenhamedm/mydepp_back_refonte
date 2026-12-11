<?php

namespace App\EventListener;

use App\Entity\AuditFinancier;
use App\Entity\ClotureRapprochement;
use App\Entity\MouvementFinancier;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Le registre des mouvements, la piste d'audit et les clôtures ne se modifient ni ne se
 * suppriment : une correction passe par une écriture d'ajustement ou de contre-passation.
 */
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::preUpdate)]
class RegistreImmuableListener
{
    private const PROTEGEES = [MouvementFinancier::class, AuditFinancier::class, ClotureRapprochement::class];

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $this->interdire($args->getObject());
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $this->interdire($args->getObject());
    }

    private function interdire(object $objet): void
    {
        foreach (self::PROTEGEES as $classe) {
            if ($objet instanceof $classe) {
                throw new \LogicException('Les écritures financières ne peuvent être ni modifiées ni supprimées.');
            }
        }
    }
}
