<?php

namespace App\Service;

use App\Entity\AuditFinancier;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Écrit la piste d'audit des données financières (jamais modifiée ni supprimée).
 */
class AuditFinancierService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function journaliser(?User $user, string $action, string $objet, mixed $avant = null, mixed $apres = null): void
    {
        $entree = new AuditFinancier(
            self::nomUtilisateur($user),
            self::libelleRole($user),
            $action,
            $objet,
            self::texte($avant),
            self::texte($apres),
            $this->requestStack->getCurrentRequest()?->getClientIp()
        );
        $this->em->persist($entree);
        $this->em->flush();
    }

    public static function nomUtilisateur(?User $user): string
    {
        if (!$user) {
            return 'Système';
        }
        $personne = $user->getPersonne();
        if ($personne && method_exists($personne, 'getNom')) {
            $nom = trim(($personne->getNom() ?? '') . ' ' . (method_exists($personne, 'getPrenoms') ? ($personne->getPrenoms() ?? '') : ''));
            if ($nom !== '') {
                return $nom;
            }
        }
        return $user->getEmail() ?? 'Utilisateur';
    }

    public static function libelleRole(?User $user): ?string
    {
        if (!$user) {
            return null;
        }
        if (\in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true)) {
            return 'Validateur';
        }
        return match ($user->getTypeUser()) {
            'COMPTABLE' => 'DAF',
            'ADMINISTRATEUR' => 'Admin',
            default => $user->getTypeUser(),
        };
    }

    private static function texte(mixed $valeur): ?string
    {
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if (is_scalar($valeur)) {
            return (string) $valeur;
        }
        return json_encode($valeur, JSON_UNESCAPED_UNICODE);
    }
}
