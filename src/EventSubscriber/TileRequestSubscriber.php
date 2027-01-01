<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Tiles\TileRequestLog;
use App\Service\Tiles\TileResponder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Beantwortet /{z}/{x}/{y}.pbf und /planet (TileJSON) auf dem Kachel-Host –
 * als früher Listener statt als Route, weil hier der Kernel die Zeit kostet,
 * nicht die Kachel. Gemessen im Prod-Modus mit OPcache, Zeit im PHP-Prozess
 * für eine 46-KB-Kachel (Median):
 *
 *   Route + Controller                          0,87 ms, 238 geladene Dateien
 *   Listener vor dem Router                     0,70 ms, 208 Dateien
 *   dazu kernel.finish_request abgekürzt        0,60 ms, 167 Dateien
 *
 * Der zweite Schritt: die übrigen Listener von kernel.finish_request räumen
 * auf, was Router, Locale und Webpack Encore für eine Anfrage angelegt haben.
 * Encore baut dafür jedes Mal seinen Cache und einen HTTP-Client zusammen. Eine
 * Kachelanfrage kommt bei keinem von ihnen vorbei – es gibt nichts aufzuräumen.
 * Aus demselben Grund endet kernel.response hier: seit dem Adminbereich hören
 * dort auch Listener der Firewall zu, die eine Kachel nichts angeht.
 *
 * Gezählt wird in kernel.terminate: unter PHP-FPM hat der Client seine Kachel
 * dann schon, eine langsame Platte hält sie nicht auf.
 *
 * Alles andere auf dem Host (/maps/..., /api/...) und jeder andere Host laufen
 * unverändert durch den Router.
 */
class TileRequestSubscriber implements EventSubscriberInterface
{
    private ?Request $answered = null;

    public function __construct(
        private readonly TileResponder $responder,
        private readonly TileRequestLog $log,
        #[Autowire('%tiles.host%')]
        private readonly string $host,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Nach DebugHandlersListener (2048), vor Sitzung (128) und Router (32).
            KernelEvents::REQUEST => ['onRequest', 512],
            // Beide vor ControllerAttributesListener (10000): schon der lädt die Expression Language.
            KernelEvents::RESPONSE => ['onResponse', 16384],
            KernelEvents::FINISH_REQUEST => ['onFinishRequest', 16384],
            KernelEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $this->host !== $request->getHost() || !\in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }

        $path = $request->getPathInfo();

        if ('/planet' === $path) {
            $event->setResponse($this->responder->tileJson($request));
        } elseif (1 === preg_match('#^/(\d{1,2})/(\d{1,8})/(\d{1,8})\.pbf$#D', $path, $match)) {
            $event->setResponse($this->responder->tile($request, (int) $match[1], (int) $match[2], (int) $match[3]));
        } else {
            return;
        }

        $this->answered = $request;
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($this->answered === $event->getRequest()) {
            // Das eine, was hier von den übrigen Listenern gebraucht wird (sonst ResponseListener).
            $event->getResponse()->setCharset('UTF-8')->prepare($event->getRequest());
            $event->stopPropagation();
        }
    }

    public function onFinishRequest(FinishRequestEvent $event): void
    {
        if ($this->answered === $event->getRequest()) {
            $this->answered = null;
            $event->stopPropagation();
        }
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $countAs = $request->attributes->get(TileResponder::COUNT_AS);

        // HEAD holt keine Kachel; so fragen Überwachungen, nicht Karten.
        if (null !== $countAs && $request->isMethod('GET')) {
            $this->log->append(...$countAs);
        }
    }
}
