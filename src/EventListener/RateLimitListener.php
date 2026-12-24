<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Limitation de débit des appels API, avant même l'authentification :
 * freine la force brute sur la connexion, le spam de réinitialisation / d'inscription,
 * l'énumération de comptes et le scraping des routes publiques.
 * Réponse : HTTP 429 + en-tête Retry-After.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 240)]
class RateLimitListener
{
    public function __construct(
        private RateLimiterFactory $loginIpLimiter,
        private RateLimiterFactory $loginCompteLimiter,
        private RateLimiterFactory $motDePasseLimiter,
        private RateLimiterFactory $inscriptionLimiter,
        private RateLimiterFactory $verifEmailLimiter,
        private RateLimiterFactory $publicLimiter,
        private RateLimiterFactory $apiLimiter,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $chemin = $request->getPathInfo();

        // Préflight CORS, routes hors API et webhooks de paiement (appelés par le prestataire) : pas de limite.
        if ($request->isMethod('OPTIONS') || !str_starts_with($chemin, '/api') || str_starts_with($chemin, '/api/paiement/webhook')) {
            return;
        }

        $ip = $request->getClientIp() ?? 'inconnue';

        foreach ($this->limitesPour($request, $chemin, $ip) as [$limiteur, $cle]) {
            $limite = $limiteur->create($cle)->consume(1);
            if (!$limite->isAccepted()) {
                $attente = max(1, $limite->getRetryAfter()->getTimestamp() - time());
                $event->setResponse(new JsonResponse([
                    'message' => 'Trop de requêtes. Réessayez dans ' . $this->formaterAttente($attente) . '.',
                    'status' => 429,
                    'retry_after' => $attente,
                ], 429, ['Retry-After' => (string) $attente]));

                return;
            }
        }
    }

    /** @return list<array{0: RateLimiterFactory, 1: string}> */
    private function limitesPour(Request $request, string $chemin, string $ip): array
    {
        $limites = [];

        if ($chemin === '/api/login' && $request->isMethod('POST')) {
            $limites[] = [$this->loginIpLimiter, $ip];
            $limites[] = [$this->loginCompteLimiter, $ip . '|' . $this->compteCible($request)];
        } elseif ($this->estRoute($chemin, ['/api/reset-password', '/api/resetpassword', '/api/reset-password-request', '/api/user/membre/mot/passe/oublie', '/api/user/modifier/passeword'])) {
            $limites[] = [$this->motDePasseLimiter, $ip];
        } elseif ($request->isMethod('POST') && $this->estRoute($chemin, ['/api/user/create', '/api/user/membre/create', '/api/create-new-user'])) {
            $limites[] = [$this->inscriptionLimiter, $ip];
        } elseif (str_starts_with($chemin, '/api/user/check/email/existe')) {
            $limites[] = [$this->verifEmailLimiter, $ip];
        } elseif (str_contains($chemin, '/public')) {
            $limites[] = [$this->publicLimiter, $ip];
        }

        $limites[] = [$this->apiLimiter, $ip];

        return $limites;
    }

    /** Compte visé par une tentative de connexion (normalisé, pour que « A@x.com » et « a@x.com » comptent ensemble). */
    private function compteCible(Request $request): string
    {
        $corps = json_decode($request->getContent(), true);
        $compte = is_array($corps) ? ($corps['email'] ?? $corps['username'] ?? '') : '';

        return hash('sha256', mb_strtolower(trim((string) $compte)));
    }

    private function estRoute(string $chemin, array $prefixes): bool
    {
        foreach ($prefixes as $prefixe) {
            if ($chemin === $prefixe || str_starts_with($chemin, $prefixe . '/')) {
                return true;
            }
        }

        return false;
    }

    private function formaterAttente(int $secondes): string
    {
        return $secondes >= 120 ? ceil($secondes / 60) . ' minutes' : $secondes . ' seconde' . ($secondes > 1 ? 's' : '');
    }
}
