<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Beantwortet Anfragen an den Kachel-Spiegel.
 *
 * Eine Kachel kommt aus dem ersten Archiv, das sie hat. Hat sie keines, geht
 * es per Umleitung zu OpenFreeMap – nie als Durchreichen durch PHP: ein
 * durchgereichter Fehlgriff blockiert einen Worker 60 bis 80 ms und staut die
 * eigenen Kacheln dahinter.
 */
final class TileResponder
{
    /**
     * Attribut der Anfrage für die Statistik: [Gebiet oder TileRequestLog::UPSTREAM, Zoomstufe].
     * Fehlt es, wird die Anfrage nicht gezählt.
     */
    public const string COUNT_AS = '_tile_count_as';

    /**
     * Die URLs tragen keinen Stand, Archive werden höchstens wöchentlich ersetzt:
     * ein Tag ohne Rückfrage, danach genügt dank ETag meist ein 304.
     */
    private const string TILE_CACHE = 'public, max-age=86400';
    /** Umleitungen und Fehlgriffe kurz: das Ziel wechselt mit jedem Stand von OpenFreeMap, Gebiete kommen dazu. */
    private const string MISS_CACHE = 'public, max-age=300';
    /** Der registrierte Typ für Vektorkacheln – und der, den OpenFreeMap hinter der Umleitung liefert. */
    private const string CONTENT_TYPE = 'application/vnd.mapbox-vector-tile';
    /** Gilt auch ohne eigenes Archiv, weil dann alles von OpenFreeMap kommt. */
    private const string ATTRIBUTION = '<a href="https://openfreemap.org" target="_blank">OpenFreeMap</a> <a href="https://www.openmaptiles.org/" target="_blank">&copy; OpenMapTiles</a> Data from <a href="https://www.openstreetmap.org/copyright" target="_blank">OpenStreetMap</a>';

    public function __construct(
        private readonly TileIndex $index,
        private readonly UpstreamTemplate $upstream,
        private readonly LoggerInterface $logger,
        // Nur das TileJSON braucht TILES_PUBLIC_URL. Als gewöhnlicher Parameter würde die Variable für
        // jede Kachel aufgelöst – gemessen 3 bis 4 µs je Anfrage, solange sie nicht gesetzt ist.
        #[Autowire(service: 'container.getenv')]
        private readonly \Closure $getEnv,
    ) {
    }

    public function tile(Request $request, int $z, int $x, int $y): Response
    {
        if ($z > TileIndex::MAX_ZOOM || $x >= 1 << $z || $y >= 1 << $z) {
            return $this->miss(Response::HTTP_NOT_FOUND);
        }

        foreach ($this->index->candidates($z, $x, $y) as $area) {
            try {
                $reader = new PmtilesReader($this->index->archivePath($area['slug']));
                $location = $reader->findTile($z, $x, $y);
                // Gilt für 200, 304 und 204. Kommt doch noch ein anderes Archiv oder die Umleitung dran, überschreibt die das.
                $request->attributes->set(self::COUNT_AS, [$area['slug'], $z]);

                if (null === $location) {
                    if ($area['exact'] && self::isInside($area['range'], $z, $x, $y)) {
                        // Per Rechteck ausgeschnitten und nicht am Rand: die Kachel gibt es auch
                        // in der Quelle nicht. Eine Umleitung brächte nur einen zweiten Fehlgriff.
                        return $this->miss(Response::HTTP_NO_CONTENT, self::TILE_CACHE);
                    }

                    continue;
                }

                // Die Kacheln liegen gzip-gepackt im Archiv und gehen so durch; ausgepackt wird nur für Clients ohne gzip.
                $gzip = 1 === preg_match('/\bgzip\b(?!\s*;\s*q=0(?:\.0*)?\s*(?:,|$))/i', (string) $request->headers->get('Accept-Encoding'));

                $response = new Response('', Response::HTTP_OK, [
                    // Stark, deshalb je Darstellung ein eigener: gepackt und ausgepackt sind verschiedene Bytes.
                    'ETag' => \sprintf('"%s-%x-%x%s"', $area['etag'], $location[0], $location[1], $gzip ? '-gz' : ''),
                    'Cache-Control' => self::TILE_CACHE,
                    'Vary' => 'Accept-Encoding',
                    'Access-Control-Allow-Origin' => '*',
                ]);

                if ($response->isNotModified($request)) {
                    return $response;
                }

                $body = $reader->read($location[0], $location[1]);

                if ($gzip) {
                    $response->headers->set('Content-Encoding', 'gzip');
                } elseif (false === $body = @gzdecode($body)) {
                    throw new \RuntimeException('cannot decompress tile');
                }

                $response->headers->set('Content-Type', self::CONTENT_TYPE);
                $response->headers->set('Content-Length', (string) \strlen($body));

                return $response->setContent($body);
            } catch (\Throwable $exception) {
                // Ein beschädigtes Archiv darf für Besucher kein 500 sein: nächstes Archiv, sonst Umleitung.
                $this->logger->error('Tile archive {slug} is not readable: {message}', ['slug' => $area['slug'], 'message' => $exception->getMessage(), 'tile' => "$z/$x/$y", 'exception' => $exception]);
            }
        }

        // Auch wenn gleich ein 404 folgt, weil die Vorlage veraltet ist: gefragt war eine Kachel, die hier fehlt.
        $request->attributes->set(self::COUNT_AS, [TileRequestLog::UPSTREAM, $z]);
        $url = $this->upstream->tileUrl($z, $x, $y);

        if (null === $url) {
            return $this->miss(Response::HTTP_NOT_FOUND);
        }

        $response = $this->miss(Response::HTTP_FOUND);
        $response->headers->set('Location', $url);

        return $response;
    }

    /**
     * TileJSON für den "url"-Eintrag der Kartenquelle im Stil.
     */
    public function tileJson(Request $request): Response
    {
        $metadata = $this->index->data()['tilejson'];
        // Das Dokument ist öffentlich cachebar, also nichts hinein, was ein einzelner Client bestimmt:
        // der Host ist hier schon gegen TILES_HOST geprüft, der Port aus dem Host-Kopf wäre es nicht.
        $base = rtrim((string) ($this->getEnv)('TILES_PUBLIC_URL'), '/') ?: $request->getScheme() . '://' . $request->getHost();

        return new Response(json_encode([
            'tilejson' => '3.0.0',
            'name' => 'maps.jetzt',
            'attribution' => ($metadata['attribution'] ?? '') ?: self::ATTRIBUTION,
            'scheme' => 'xyz',
            'tiles' => [$base . '/{z}/{x}/{y}.pbf'],
            'minzoom' => 0,
            'maxzoom' => TileIndex::MAX_ZOOM,
            'bounds' => [-180, -85.05113, 180, 85.05113],
            'vector_layers' => $metadata['vector_layers'] ?? [],
        ], \JSON_UNESCAPED_SLASHES), Response::HTTP_OK, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=3600',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    private function miss(int $status, string $cacheControl = self::MISS_CACHE): Response
    {
        // CORS auch hier: der Browser prüft jede Antwort einer Umleitungskette.
        return new Response('', $status, ['Cache-Control' => $cacheControl, 'Access-Control-Allow-Origin' => '*']);
    }

    /**
     * Echt innerhalb des Kachelbereichs, nicht in dessen äußerster Reihe: dort
     * kann unsere Rechnung um eine Kachel von der des Ausschneidens abweichen.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $range
     */
    private static function isInside(array $range, int $z, int $x, int $y): bool
    {
        $shift = TileIndex::MAX_ZOOM - $z;

        return $x > $range[0] >> $shift && $x < $range[1] >> $shift && $y > $range[2] >> $shift && $y < $range[3] >> $shift;
    }
}
