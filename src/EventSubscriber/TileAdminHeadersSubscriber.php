<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Nichts aus dem Adminbereich darf in einen Cache, einen Suchindex oder einen
 * fremden Rahmen – auch keine Umleitung und keine Fehlerseite.
 *
 * Auf kernel.response hört der Subscriber nur für diese Anfragen. Dauerhaft
 * angemeldet liefe er auch für jede Kachel; TileRequestSubscriber antwortet mit
 * Priorität 512, bis hierher kommt eine Kachelanfrage nicht.
 */
class TileAdminHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        #[Autowire('%tiles.host%')]
        private readonly string $host,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Vor dem Router (32), damit auch dessen 404 die Köpfe bekommt.
        return [KernelEvents::REQUEST => ['onRequest', 64]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && $this->host === $event->getRequest()->getHost() && 1 === preg_match('#^/admin(/|$)#', rawurldecode($event->getRequest()->getPathInfo()))) {
            // Meldet sich nach der Antwort wieder ab: ein Prozess, der mehrere Anfragen bedient, gäbe sonst Kacheln "no-store" mit.
            $this->dispatcher->addListener(KernelEvents::RESPONSE, $listener = function (ResponseEvent $event) use (&$listener): void {
                if ($event->isMainRequest()) {
                    $this->dispatcher->removeListener(KernelEvents::RESPONSE, $listener);
                    $event->getResponse()->headers->add([
                        'Cache-Control' => 'no-store, private',
                        'X-Robots-Tag' => 'noindex, nofollow',
                        'Content-Security-Policy' => "frame-ancestors 'none'",
                    ]);
                }
            });
        }
    }
}
