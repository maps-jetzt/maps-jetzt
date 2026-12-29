<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Service\Tiles\PmtilesReader;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileRequestLog;
use App\Service\Tiles\UpstreamTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Der Kachel-Spiegel von außen: ohne Datenbank, ohne Netz, auf den Testarchiven.
 */
class TileHttpTest extends WebTestCase
{
    private const string HOST = 'tiles.maps.jetzt';
    private const string TEMPLATE = 'https://tiles.openfreemap.org/planet/20261220_080001_pt/{z}/{x}/{y}.pbf';

    private string $dir;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        TileFixtures::setEnv(['TILES_DIR' => $this->dir, 'TILES_STATS_DIR' => $this->dir . '/stats', 'TILES_HOST' => self::HOST, 'TILES_PUBLIC_URL' => '']);

        TileFixtures::copyTo($this->dir);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();

        $this->client = static::createClient([], ['HTTP_HOST' => self::HOST]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TileFixtures::restoreEnv();
        TileFixtures::removeDir($this->dir);
    }

    public function testTileIsPassedThroughGzipped(): void
    {
        $response = $this->tile(TileFixtures::TILE_IN_BOTH, ['HTTP_ACCEPT_ENCODING' => 'gzip, deflate, br']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/vnd.mapbox-vector-tile', $response->headers->get('Content-Type'));
        self::assertSame('gzip', $response->headers->get('Content-Encoding'));
        self::assertSame('Accept-Encoding', $response->headers->get('Vary'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('max-age=86400, public', $response->headers->get('Cache-Control'));
        self::assertMatchesRegularExpression('/^"[a-f0-9]{10}-[a-f0-9]+-[a-f0-9]+-gz"$/', $response->headers->get('ETag'));
        self::assertSame((string) \strlen($response->getContent()), $response->headers->get('Content-Length'));

        // Der ETag nennt Archiv, Offset und Länge – zwei Kacheln desselben Archivs teilen sich nie einen.
        [$offset, $length] = new PmtilesReader($this->dir . '/city.pmtiles')->findTile(...TileFixtures::TILE_IN_BOTH);
        self::assertSame(\sprintf('"%s-%x-%x-gz"', new TileIndex($this->dir)->data()['areas'][0]['etag'], $offset, $length), $response->headers->get('ETag'));
        self::assertNotSame($response->headers->get('ETag'), $this->tile([14, 8648, 5295], ['HTTP_ACCEPT_ENCODING' => 'gzip'])->headers->get('ETag'));

        // Byte für Byte, was im Archiv des neueren Gebiets liegt.
        self::assertSame(new PmtilesReader($this->dir . '/city.pmtiles')->getTile(...TileFixtures::TILE_IN_BOTH), $response->getContent());
        self::assertSame(TileFixtures::body('city', ...TileFixtures::TILE_IN_BOTH), gzdecode($response->getContent()));
    }

    public function testTileIsUnpackedForClientsWithoutGzip(): void
    {
        $gzipped = $this->tile(TileFixtures::TILE_IN_BOTH, ['HTTP_ACCEPT_ENCODING' => 'gzip']);

        foreach ([[], ['HTTP_ACCEPT_ENCODING' => 'identity'], ['HTTP_ACCEPT_ENCODING' => 'br, gzip;q=0']] as $server) {
            $response = $this->tile(TileFixtures::TILE_IN_BOTH, $server);

            self::assertSame(200, $response->getStatusCode());
            self::assertFalse($response->headers->has('Content-Encoding'));
            self::assertSame('Accept-Encoding', $response->headers->get('Vary'));
            self::assertSame(TileFixtures::body('city', ...TileFixtures::TILE_IN_BOTH), $response->getContent());
            self::assertSame((string) \strlen($response->getContent()), $response->headers->get('Content-Length'));
            self::assertMatchesRegularExpression('/^"[a-f0-9-]+[^z]"$/', $response->headers->get('ETag'));
            self::assertNotSame($gzipped->headers->get('ETag'), $response->headers->get('ETag'), 'andere Bytes, anderer ETag');
        }

        self::assertSame('gzip', $this->tile(TileFixtures::TILE_IN_BOTH, ['HTTP_ACCEPT_ENCODING' => 'br;q=1.0, gzip;q=0.5'])->headers->get('Content-Encoding'));
    }

    public function testMatchingEtagGivesNotModified(): void
    {
        $gzip = ['HTTP_ACCEPT_ENCODING' => 'gzip'];
        $etag = $this->tile(TileFixtures::TILE_IN_BOTH, $gzip)->headers->get('ETag');

        $response = $this->tile(TileFixtures::TILE_IN_BOTH, $gzip + ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame($etag, $response->headers->get('ETag'));
        self::assertSame('max-age=86400, public', $response->headers->get('Cache-Control'));
        self::assertFalse($response->headers->has('Content-Encoding'));

        // Der ETag der gepackten Fassung passt nicht zur ausgepackten, und ein fremder gar nicht.
        self::assertSame(200, $this->tile(TileFixtures::TILE_IN_BOTH, ['HTTP_IF_NONE_MATCH' => $etag])->getStatusCode());
        self::assertSame(200, $this->tile(TileFixtures::TILE_IN_BOTH, $gzip + ['HTTP_IF_NONE_MATCH' => '"anders"'])->getStatusCode());
    }

    public function testEtagChangesWhenTheArchiveIsReplaced(): void
    {
        $before = $this->tile(TileFixtures::TILE_IN_BOTH)->headers->get('ETag');

        touch($this->dir . '/city.pmtiles', time() + 60);
        clearstatcache();
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();

        $response = $this->tile(TileFixtures::TILE_IN_BOTH, ['HTTP_IF_NONE_MATCH' => $before]);
        self::assertSame(200, $response->getStatusCode());
        self::assertNotSame($before, $response->headers->get('ETag'));
    }

    public function testHeadGetsHeadersWithoutBody(): void
    {
        $this->client->request('HEAD', '/14/8647/5294.pbf', server: ['HTTP_ACCEPT_ENCODING' => 'gzip']);
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('gzip', $response->headers->get('Content-Encoding'));
        self::assertSame('', $response->getContent());
    }

    public function testLowZoomsComeFromTheBaseArchive(): void
    {
        $response = $this->tile([3, 4, 2]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(TileFixtures::body('world', 3, 4, 2), $response->getContent());
    }

    public function testOlderAreaAnswersWhereTheNewerOneHasNoTile(): void
    {
        self::assertSame(TileFixtures::body('region', ...TileFixtures::TILE_CITY_HOLE), $this->tile(TileFixtures::TILE_CITY_HOLE)->getContent());
        self::assertSame(TileFixtures::body('region', ...TileFixtures::TILE_REGION_ONLY), $this->tile(TileFixtures::TILE_REGION_ONLY)->getContent());
    }

    /**
     * region ist per Rechteck ausgeschnitten: was mitten darin fehlt, gibt es
     * auch bei OpenFreeMap nicht. Also "leer" statt einer nutzlosen Umleitung.
     */
    public function testAbsentTileInsideARectangleAreaIsEmptyNotRedirected(): void
    {
        $this->storeTemplate();
        $response = $this->tile(TileFixtures::TILE_REGION_HOLE);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertFalse($response->headers->has('Location'));
        self::assertSame('max-age=86400, public', $response->headers->get('Cache-Control'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    /**
     * Dieselbe Lücke, aber das Gebiet ist entlang eines Polygons ausgeschnitten: dort
     * fehlen Kacheln mit Absicht, "leer" wäre eine falsche Auskunft für einen ganzen Tag.
     */
    public function testAbsentTileInsideAPolygonAreaIsRedirectedNotEmpty(): void
    {
        $sidecar = $this->dir . '/region.json';
        file_put_contents($sidecar, json_encode(['region' => true] + json_decode(file_get_contents($sidecar), true)));
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->storeTemplate();

        $response = $this->tile(TileFixtures::TILE_REGION_HOLE);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('max-age=300, public', $response->headers->get('Cache-Control'));
    }

    /**
     * In der äußersten Reihe eines Gebiets ist nicht sicher, dass die Kachel
     * zum Ausschnitt gehörte – dort lieber umleiten als eine Lücke behaupten.
     */
    public function testAbsentTileOnTheEdgeOfAnAreaIsRedirected(): void
    {
        $this->storeTemplate();

        self::assertSame(302, $this->tile(TileFixtures::TILE_REGION_EDGE_HOLE)->getStatusCode());
    }

    public function testTileOutsideAllAreasIsRedirectedToTheUpstreamTemplate(): void
    {
        $this->storeTemplate();
        $response = $this->tile(TileFixtures::TILE_OUTSIDE, ['HTTP_ACCEPT_ENCODING' => 'gzip']);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://tiles.openfreemap.org/planet/20261220_080001_pt/14/8800/5373.pbf', $response->headers->get('Location'));
        self::assertSame('max-age=300, public', $response->headers->get('Cache-Control'));
        // Der Browser prüft CORS auch auf der Umleitung selbst.
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('', $response->getContent());
    }

    public function testWithoutUpstreamTemplateOutsideTilesAreNotFound(): void
    {
        $response = $this->tile(TileFixtures::TILE_OUTSIDE);

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->headers->has('Location'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testExpiredUpstreamTemplateIsNotUsed(): void
    {
        $ttl = static::getContainer()->getParameter('tiles.upstream_ttl');
        $this->putUpstreamFile(json_encode(['template' => self::TEMPLATE, 'fetched_at' => time() - $ttl - 60]));
        self::assertSame(404, $this->tile(TileFixtures::TILE_OUTSIDE)->getStatusCode());

        $this->putUpstreamFile(json_encode(['template' => self::TEMPLATE, 'fetched_at' => time() - $ttl + 60]));
        self::assertSame(302, $this->tile(TileFixtures::TILE_OUTSIDE)->getStatusCode());

        $this->putUpstreamFile('kein JSON');
        self::assertSame(404, $this->tile(TileFixtures::TILE_OUTSIDE)->getStatusCode());
    }

    public function testZoomAboveTheMaximumAndImpossibleTilesAreNotFound(): void
    {
        $this->storeTemplate();

        foreach ([[15, 17294, 10588], [22, 1, 1], [3, 8, 0], [14, 8647, 16384]] as $tile) {
            $response = $this->tile($tile);

            self::assertSame(404, $response->getStatusCode(), implode('/', $tile));
            self::assertFalse($response->headers->has('Location'), 'Clients vergrößern selbst; kein Umweg über OpenFreeMap');
        }
    }

    public function testMissingIndexDoesNotBreakRequests(): void
    {
        unlink($this->dir . '/' . TileIndex::FILE);
        self::assertSame(404, $this->tile(TileFixtures::TILE_IN_BOTH)->getStatusCode());

        $this->storeTemplate();
        self::assertSame(302, $this->tile(TileFixtures::TILE_IN_BOTH)->getStatusCode());
        self::assertSame(302, $this->tile([3, 4, 2])->getStatusCode());
    }

    public static function tilePathAndTileJson(): array
    {
        return [['/14/8647/5294.pbf', 302], ['/planet', 200]];
    }

    #[DataProvider('tilePathAndTileJson')]
    public function testBrokenIndexFileDoesNotBreakRequests(string $path, int $status): void
    {
        file_put_contents($this->dir . '/' . TileIndex::FILE, '<?php return array ( "format" => 1, "areas" => array ( 0 => array ( "slug" =>');
        $this->storeTemplate();
        $logger = $this->collectLogs();

        $this->client->request('GET', $path);

        self::assertSame($status, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('app:tiles:index', $logger->records[0][1]);
    }

    public function testDamagedArchiveIsLoggedAndTheNextCandidateAnswers(): void
    {
        file_put_contents($this->dir . '/city.pmtiles', str_repeat('kaputt', 100));
        $logger = $this->collectLogs();

        $response = $this->tile(TileFixtures::TILE_IN_BOTH);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(TileFixtures::body('region', ...TileFixtures::TILE_IN_BOTH), $response->getContent());
        self::assertCount(1, $logger->records);
        self::assertSame(['error', 'city'], [$logger->records[0][0], $logger->records[0][2]['slug']]);
    }

    public function testDamagedArchivesEndInARedirectNotAnError(): void
    {
        // Abgeschnitten: Kopf und Verzeichnisse stimmen noch, die Kacheldaten fehlen.
        foreach (['city', 'region'] as $slug) {
            $bytes = file_get_contents($this->dir . "/$slug.pmtiles");
            file_put_contents($this->dir . "/$slug.pmtiles", substr($bytes, 0, (int) (\strlen($bytes) / 3)));
        }

        $this->storeTemplate();
        $logger = $this->collectLogs();

        $response = $this->tile(TileFixtures::TILE_IN_BOTH);

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(2, $logger->records);
    }

    public function testMissingArchiveFileFallsThrough(): void
    {
        unlink($this->dir . '/city.pmtiles');
        $logger = $this->collectLogs();

        self::assertSame(TileFixtures::body('region', ...TileFixtures::TILE_IN_BOTH), $this->tile(TileFixtures::TILE_IN_BOTH)->getContent());
        self::assertCount(1, $logger->records);
    }

    public function testTileJsonDescribesThisHost(): void
    {
        $this->client->request('GET', '/planet');
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('max-age=3600, public', $response->headers->get('Cache-Control'));

        $tileJson = json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('3.0.0', $tileJson['tilejson']);
        self::assertSame(['http://tiles.maps.jetzt/{z}/{x}/{y}.pbf'], $tileJson['tiles']);
        self::assertSame([0, 14], [$tileJson['minzoom'], $tileJson['maxzoom']]);
        self::assertSame('water', $tileJson['vector_layers'][0]['id']);
        // Aus den Metadaten des Archivs, nicht der eingebaute Ersatztext (der nennt OpenFreeMap).
        self::assertSame('<a href="https://www.openstreetmap.org/copyright">&copy; OpenStreetMap contributors</a>', $tileJson['attribution']);
    }

    /**
     * Das TileJSON darf eine Stunde in fremden Caches liegen. Was ein einzelner Client im
     * Host-Kopf mitschickt, hat darin nichts verloren – sonst bekämen alle seine Kachel-URL.
     */
    public function testTileJsonDoesNotEchoThePortOfTheHostHeader(): void
    {
        $this->client->request('GET', '/planet', server: ['HTTP_HOST' => self::HOST . ':4444']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['http://tiles.maps.jetzt/{z}/{x}/{y}.pbf'], json_decode($this->client->getResponse()->getContent(), true)['tiles']);
    }

    public function testTileJsonUsesTheConfiguredPublicUrl(): void
    {
        TileFixtures::setEnv(['TILES_PUBLIC_URL' => 'https://kacheln.example.org:8443/']);
        $this->client->request('GET', '/planet');

        self::assertSame(['https://kacheln.example.org:8443/{z}/{x}/{y}.pbf'], json_decode($this->client->getResponse()->getContent(), true)['tiles']);
    }

    public function testTileJsonWorksWithoutIndex(): void
    {
        unlink($this->dir . '/' . TileIndex::FILE);
        $this->client->request('GET', '/planet', server: ['HTTPS' => 'on']);

        $tileJson = json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['https://tiles.maps.jetzt/{z}/{x}/{y}.pbf'], $tileJson['tiles']);
        self::assertSame([], $tileJson['vector_layers']);
        self::assertStringContainsString('OpenFreeMap', $tileJson['attribution']);
    }

    public function testOtherHostsDoNotServeTiles(): void
    {
        $this->storeTemplate();

        foreach (['maps.jetzt', 'localhost', 'tiles.maps.jetzt.example.org'] as $host) {
            foreach (['/14/8647/5294.pbf', '/14/8800/5373.pbf', '/planet'] as $path) {
                $this->client->request('GET', $path, server: ['HTTP_HOST' => $host]);

                self::assertSame(404, $this->client->getResponse()->getStatusCode(), "$host$path");
                self::assertFalse($this->client->getResponse()->headers->has('ETag'));
            }
        }
    }

    public function testOtherMethodsAndPathsOnTheTilesHostGoThroughTheRouter(): void
    {
        $this->client->request('POST', '/14/8647/5294.pbf');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->client->getResponse()->headers->has('ETag'));

        foreach (['/14/8647/5294.png', '/14/8647/5294.pbf/x', '/a/b/c.pbf', '/14/8647.pbf'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    /**
     * Die gemessene Abkürzung: nach einer Kachel laufen die Aufräum-Listener von Router,
     * Locale und Encore nicht (sie bauten sonst je Anfrage Router und HTTP-Client zusammen).
     */
    public function testTileRequestsSkipTheRemainingFinishRequestListeners(): void
    {
        $calls = $this->countFinishRequestListenerCalls();

        self::assertSame(200, $this->tile(TileFixtures::TILE_IN_BOTH)->getStatusCode());
        self::assertSame(0, $calls->count);
    }

    public function testOtherRequestsOnTheTilesHostKeepTheirFinishRequestListeners(): void
    {
        $calls = $this->countFinishRequestListenerCalls();

        $this->client->request('GET', '/14/8647/5294.png');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertGreaterThan(0, $calls->count);
    }

    public function testRequestsAreCountedForTheArchiveThatAnswered(): void
    {
        $this->storeTemplate();
        $etag = $this->tile(TileFixtures::TILE_IN_BOTH)->headers->get('ETag');
        self::assertSame(304, $this->tile(TileFixtures::TILE_IN_BOTH, ['HTTP_IF_NONE_MATCH' => $etag])->getStatusCode());
        // Fehlt in city, kommt aus region – und zählt nur dort.
        self::assertSame(200, $this->tile(TileFixtures::TILE_CITY_HOLE)->getStatusCode());
        self::assertSame(204, $this->tile(TileFixtures::TILE_REGION_HOLE)->getStatusCode());
        self::assertSame(200, $this->tile([3, 4, 2])->getStatusCode());
        self::assertSame(302, $this->tile(TileFixtures::TILE_OUTSIDE)->getStatusCode());

        self::assertSame(['14 city', '14 city', '14 region', '14 region', '3 world', '14 _upstream'], $this->countedRequests());
    }

    public function testMissWithoutUpstreamTemplateCountsLikeARedirect(): void
    {
        self::assertSame(404, $this->tile(TileFixtures::TILE_OUTSIDE)->getStatusCode());
        self::assertSame(['14 _upstream'], $this->countedRequests());
    }

    public function testDamagedArchiveIsNotCountedAsTheAnswer(): void
    {
        foreach (['city', 'region'] as $slug) {
            $bytes = file_get_contents($this->dir . "/$slug.pmtiles");
            file_put_contents($this->dir . "/$slug.pmtiles", substr($bytes, 0, (int) (\strlen($bytes) / 3)));
        }

        $this->storeTemplate();
        $this->collectLogs();

        self::assertSame(302, $this->tile(TileFixtures::TILE_IN_BOTH)->getStatusCode());
        self::assertSame(['14 _upstream'], $this->countedRequests());
    }

    public function testOtherRequestsAreNotCounted(): void
    {
        $this->storeTemplate();
        $this->client->request('HEAD', '/14/8647/5294.pbf');
        $this->client->request('GET', '/planet');
        $this->client->request('GET', '/14/8647/5294.png');
        $this->tile([15, 17294, 10588]);
        $this->tile([3, 8, 0]);
        $this->client->request('GET', '/14/8647/5294.pbf', server: ['HTTP_HOST' => 'maps.jetzt']);

        self::assertSame([], $this->countedRequests());
    }

    /**
     * Vor kernel.terminate hat der Client seine Kachel noch nicht; bis dahin darf nichts geschrieben sein.
     */
    public function testNothingIsWrittenBeforeTheResponseIsSent(): void
    {
        $before = null;
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::TERMINATE, function () use (&$before): void {
            $before = $this->countedRequests();
        }, 4096);

        $this->tile(TileFixtures::TILE_IN_BOTH);

        self::assertSame([], $before);
        self::assertSame(['14 city'], $this->countedRequests());
    }

    public function testTileIsServedWhenCountingIsImpossible(): void
    {
        // Eine Datei, wo das Verzeichnis sein müsste: weder anlegen noch schreiben klappt, auch nicht als root.
        file_put_contents($this->dir . '/stats', '');
        $logger = $this->collectLogs();

        self::assertSame(200, $this->tile(TileFixtures::TILE_IN_BOTH)->getStatusCode());
        self::assertSame([], $logger->records);
    }

    /**
     * Der Listener greift nur seine beiden Pfade; alles andere auf dem
     * Kachel-Host verhält sich wie auf der Hauptseite.
     */
    public function testExistingRoutesStillWorkOnTheTilesHost(): void
    {
        $mapsDir = static::getContainer()->getParameter('kernel.project_dir') . '/public/maps';
        is_dir($mapsDir) || mkdir($mapsDir, 0755, true);
        $filename = md5('tile-mirror-test-' . uniqid()) . '.png';
        file_put_contents($mapsDir . '/' . $filename, 'fake-png');

        try {
            $this->client->request('GET', '/maps/' . $filename);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        } finally {
            unlink($mapsDir . '/' . $filename);
        }

        // Auch der Token-Schutz der API läuft weiter.
        $this->client->request('POST', '/api/static-map', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param array{0: int, 1: int, 2: int} $tile
     */
    private function tile(array $tile, array $server = []): Response
    {
        $this->client->request('GET', \sprintf('/%d/%d/%d.pbf', ...$tile), server: $server);

        return $this->client->getResponse();
    }

    /**
     * @return list<string> "<Zoomstufe> <Gebiet>" je gezählter Anfrage; prüft nebenbei, dass sonst nur der Tag dasteht
     */
    private function countedRequests(): array
    {
        $lines = @file($this->dir . '/stats/' . TileRequestLog::FILE, \FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static function (string $line): string {
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{1,2} [a-z_-]+$/D', $line);

            return substr($line, 11);
        }, $lines);
    }

    /**
     * Hängt für die nächste Anfrage einen Listener mit gewöhnlicher Priorität an kernel.finish_request.
     */
    private function countFinishRequestListenerCalls(): \stdClass
    {
        $calls = new \stdClass();
        $calls->count = 0;
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::FINISH_REQUEST, static function () use ($calls): void {
            ++$calls->count;
        });

        return $calls;
    }

    /**
     * Schreibt die Vorlagendatei direkt. Mit APCu bliebe der vorige Inhalt eine Minute gültig, deshalb leeren.
     */
    private function putUpstreamFile(string $content): void
    {
        file_put_contents($this->dir . '/' . UpstreamTemplate::FILE, $content);

        if (\function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_clear_cache();
        }
    }

    private function storeTemplate(): void
    {
        new UpstreamTemplate($this->dir, 3600)->store(self::TEMPLATE);
    }

    /**
     * Ersetzt den Logger für die nächste Anfrage (danach startet der Testkernel neu) und sammelt Fehlermeldungen.
     */
    private function collectLogs(): AbstractLogger
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: mixed, 1: string|\Stringable, 2: array}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                // Im Testkernel schreibt auch der Event-Dispatcher mit; hier zählen nur Fehler.
                if ('error' === $level) {
                    $this->records[] = [$level, $message, $context];
                }
            }
        };

        static::getContainer()->set('logger', $logger);

        return $logger;
    }
}
