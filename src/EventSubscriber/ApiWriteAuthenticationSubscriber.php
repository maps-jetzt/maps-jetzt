<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Verändernde Anfragen unterhalb von /api brauchen "Authorization: Bearer <token>"
 * mit einem Token aus STATIC_MAP_API_TOKENS. Ohne konfiguriertes Token ist nichts erlaubt.
 */
class ApiWriteAuthenticationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%env(STATIC_MAP_API_TOKENS)%')]
        private readonly string $apiTokens,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 8]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->isMethodSafe() || !str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        if (!$this->isAuthorized($request)) {
            $event->setResponse(new JsonResponse(
                ['error' => 'A valid API token is required'],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            ));
        }
    }

    private function isAuthorized(Request $request): bool
    {
        $header = (string) $request->headers->get('Authorization', '');

        if (!str_starts_with($header, 'Bearer ')) {
            return false;
        }

        $given = trim(substr($header, 7));

        foreach (explode(',', $this->apiTokens) as $token) {
            $token = trim($token);

            if ('' !== $token && hash_equals($token, $given)) {
                return true;
            }
        }

        return false;
    }
}
