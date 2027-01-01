<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Command\TilesCitiesCommand;
use App\Entity\TileAdminInvitation;
use App\Entity\TileAdminPasskey;
use App\Entity\TileCity;
use App\Entity\TileJob;
use App\Entity\TileRequestCount;
use App\Repository\TileCityRepository;
use App\Service\Tiles\CityImporter;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileAreaNotRefreshable;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileQueue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Städte abrufen, auswählen und Gebiete anfordern, von außen und ohne Netz.
 */
class TileAdminCityTest extends WebTestCase
{
    private const string HOST = 'tiles.maps.jetzt';
    private const string VERSION = '20261227_080001_pt';

    private string $dir;
    private KernelBrowser $client;
    /** @var list<array{url: string, headers: list<string>}> */
    private array $requested = [];

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        TileFixtures::setEnv([
            'TILES_DIR' => $this->dir,
            'TILES_STATS_DIR' => $this->dir . '/stats',
            'TILES_HOST' => self::HOST,
            'TILES_PUBLIC_URL' => '',
            'DATABASE_URL' => 'sqlite:///' . $this->dir . '/test.sqlite',
        ]);
        $this->client = static::createClient([], ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on']);

        // Vor dem ersten Schreiben: nie versehentlich in die Datenbank des Projekts.
        self::assertInstanceOf(SQLitePlatform::class, self::getContainer()->get(Connection::class)->getDatabasePlatform());
        $entityManager = $this->entityManager();
        $entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        new SchemaTool($entityManager)->createSchema(array_map($entityManager->getClassMetadata(...), [TileRequestCount::class, TileAdminPasskey::class, TileAdminInvitation::class, TileCity::class, TileJob::class]));
        $entityManager->persist($passkey = new TileAdminPasskey('test', 'Test', '{}'));
        $entityManager->flush();
        $this->client->loginUser($passkey, 'tiles_admin');
        file_put_contents($this->dir . '/' . PlanetLocator::FILE, json_encode(['version' => self::VERSION, 'checked_at' => time()]));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TileFixtures::restoreEnv();
        TileFixtures::removeDir($this->dir);
    }

    public function testImportTakesOnlyWhatIsUsable(): void
    {
        $result = $this->import([
            self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0, 1834244),
            self::entry(242, 'New York', 'new york', 40.75, -73.98, 8537673),
            self::entry(3, 'Luleå', 'luleå', 65.58, 22.15, 0),
            self::entry(4, 'Antibes', 'antibes', 0.0, 0.0),
            self::entry(5, 'Ohne', 'ohne', null, null),
            // Gleiche Kennung nach dem Umschreiben, und eine, die aus dem Verzeichnis führen will.
            self::entry(6, 'Lulea', 'lulea', 1.0, 1.0),
            self::entry(7, "<script>alert(1)</script>\n\u{202E}", '../../etc/passwd', 200, 'x', -5, '<b>'),
            self::entry(8, '???', '???', 1, 1),
            // Unbrauchbar. Neunstellig ist das Längste, was die Adressen im Adminbereich nehmen.
            self::entry(1_000_000_000, 'Zu groß', 'zu-gross', 1, 1),
            self::entry(0, 'Null', 'null', 1, 1),
            ['id' => '9', 'name' => 'Text'],
            ['id' => 10, 'name' => ['x'], 'main_slug' => ['slug' => 'x']],
            ['id' => 11, 'name' => 'Ohne Slug', 'main_slug' => 'x'],
            'quatsch',
            null,
        ]);

        self::assertSame(['total' => 8, 'new' => 8, 'missing' => 0, 'skipped' => 7], $result);
        self::assertSame([1 => 'hamburg', 242 => 'new-york', 3 => 'lulea', 4 => 'antibes', 5 => 'ohne', 6 => 'lulea-6', 7 => 'etc-passwd', 8 => 'city'], array_map(static fn (TileCity $city): string => $city->getArea(), $this->all()));
        self::assertSame([30, 30, 15], [$this->city(1)->getEffectiveRadius(), $this->city(242)->getEffectiveRadius(), $this->city(3)->getEffectiveRadius()]);
        self::assertNull($this->city(4)->getLatitude(), '0/0 ist keine Lage');
        self::assertSame(['<script>alert(1)</script>', null, null, null], [$this->city(7)->getName(), $this->city(7)->getLatitude(), $this->city(7)->getPopulation(), $this->city(7)->getTimezone()]);
        self::assertFalse($this->city(1)->isNew(), 'beim ersten Abruf ist nichts neu');

        self::assertSame('https://criticalmass.in/api/city?size=5000', $this->requested[0]['url']);
        self::assertContains('User-Agent: tile-mirror/1.0', $this->requested[0]['headers']);

        $crawler = $this->client->request('GET', '/admin/cities');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('&lt;script&gt;alert(1)', $this->client->getResponse()->getContent());
        self::assertCount(8, $crawler->filter('tbody tr'));
        $this->client->request('GET', '/admin/cities/7');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<script>alert', $this->client->getResponse()->getContent());
    }

    public function testVanishedCitiesAreMarkedAndGapsChangeNothing(): void
    {
        $cities = array_map(static fn (int $id): array => self::entry($id, "Stadt $id", "stadt-$id", 50.0, 10.0, 600000), range(1, 4));
        $this->import($cities);
        $this->choose([1]);

        // 1 ohne Lage und Einwohner, 2 unbrauchbar, 3 fehlt, 5 ist neu.
        $result = $this->import([self::entry(1, 'Umbenannt', 'neuer-slug', null, null), ['id' => 2], $cities[3], self::entry(5, 'Fünf', 'fuenf', 51.0, 11.0)]);

        self::assertSame(['total' => 3, 'new' => 1, 'missing' => 1, 'skipped' => 1], $result);
        self::assertSame(['Umbenannt', 'stadt-1', 50.0, 30, true], [$this->city(1)->getName(), $this->city(1)->getArea(), $this->city(1)->getLatitude(), $this->city(1)->getEffectiveRadius(), $this->city(1)->isMirrored()]);
        self::assertSame([false, true], [$this->city(2)->isMissing(), $this->city(3)->isMissing()]);
        self::assertTrue($this->city(5)->isNew());

        self::assertSame(['Fünf'], $this->names($this->client->request('GET', '/admin/cities?filter=new')));
        self::assertSame(['Stadt 3'], $this->names($this->client->request('GET', '/admin/cities?filter=missing')));

        $this->import($cities);
        self::assertFalse($this->city(3)->isMissing(), 'wieder da');
    }

    #[DataProvider('badAnswers')]
    public function testABadAnswerChangesNothing(MockResponse $response): void
    {
        $this->import(array_map(static fn (int $id): array => self::entry($id, "Stadt $id", "stadt-$id", 50.0, 10.0), range(1, 5)));
        $before = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT * FROM tile_city');

        // Über die Oberfläche: kein Fehler 500, sondern eine Meldung.
        $crawler = $this->client->request('GET', '/admin/cities');
        $this->client->disableReboot();
        self::getContainer()->set(CityImporter::class, $this->importer($response));
        $this->client->submit($crawler->selectButton('Von criticalmass.in abrufen')->form());
        self::assertResponseRedirects('/admin/cities');
        self::assertStringContainsString('unverändert', $this->client->followRedirect()->filter('.alert-danger')->text());

        self::assertSame($before, self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT * FROM tile_city'));
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function badAnswers(): iterable
    {
        yield 'Fehler' => [new MockResponse('[]', ['http_code' => 500])];
        yield 'leer' => [new MockResponse('')];
        yield 'leere Liste' => [new MockResponse('[]')];
        yield 'HTML' => [new MockResponse('<html>Wartung</html>')];
        yield 'abgeschnitten' => [new MockResponse('[{"id":1,"name":"Stadt 1"')];
        yield 'Fehlerobjekt' => [new MockResponse('{"error":{"id":1,"name":"x","main_slug":{"slug":"x"}}}')];
        yield 'nur eine von fünf' => [new MockResponse(json_encode([self::entry(1, 'Stadt 1', 'stadt-1', 50.0, 10.0)]))];
        yield 'lauter andere' => [new MockResponse(json_encode(array_map(static fn (int $id): array => self::entry($id, "Fremd $id", "fremd-$id", 50.0, 10.0), range(100, 110))))];
        yield 'zu groß' => [new MockResponse(json_encode(array_map(static fn (int $id): array => self::entry($id, "Stadt $id", "stadt-$id", 50.0, 10.0), range(1, 5))) . str_repeat(' ', 1 << 20))];
        yield 'keine Verbindung' => [new MockResponse('', ['error' => 'host unreachable'])];
    }

    public function testForceAcceptsAMuchShorterList(): void
    {
        $this->import(array_map(static fn (int $id): array => self::entry($id, "Stadt $id", "stadt-$id", 50.0, 10.0), range(1, 5)));

        self::assertSame(4, $this->importer(new MockResponse(json_encode([self::entry(1, 'Stadt 1', 'stadt-1', 50.0, 10.0)])))->import(force: true)['missing']);
    }

    /**
     * @param list<float>|null $expected
     */
    #[DataProvider('places')]
    public function testBoundingBox(float $latitude, float $longitude, int $radius, ?array $expected): void
    {
        $city = new TileCity(1, 'x', 0);
        $city->update(['name' => 'X', 'slug' => 'x', 'latitude' => $latitude, 'longitude' => $longitude, 'population' => null, 'timezone' => null], 0);
        $city->setRadius($radius);

        if (null === $expected) {
            $this->expectException(TileAreaNotRefreshable::class);
        }

        $bbox = $city->bbox();
        self::assertEqualsWithDelta($expected, $bbox, 0.001);

        // Jeder Punkt des Kreises liegt im Rechteck, und keine Seite ist weiter weg als nötig.
        $distance = $radius / 6371;
        $longitudes = $latitudes = [];

        for ($bearing = 0.0; $bearing < 2 * M_PI; $bearing += 0.001) {
            $lat = asin(sin(deg2rad($latitude)) * cos($distance) + cos(deg2rad($latitude)) * sin($distance) * cos($bearing));
            $latitudes[] = rad2deg($lat);
            $longitudes[] = $longitude + rad2deg(atan2(sin($bearing) * sin($distance) * cos(deg2rad($latitude)), cos($distance) - sin(deg2rad($latitude)) * sin($lat)));
        }

        self::assertEqualsWithDelta([min($longitudes), min($latitudes), max($longitudes), max($latitudes)], $bbox, 0.0001);
        self::assertGreaterThanOrEqual(max($longitudes), $bbox[2]);
        self::assertLessThanOrEqual(min($latitudes), $bbox[1]);
    }

    /**
     * @return iterable<string, array{float, float, int, ?list<float>}>
     */
    public static function places(): iterable
    {
        yield 'Äquator' => [0.0, 10.0, 100, [9.1007, -0.8993, 10.8993, 0.8993]];
        yield 'Hamburg' => [53.55, 10.0, 30, [9.5459, 53.2802, 10.4541, 53.8198]];
        yield 'Tromsø' => [69.65, 18.96, 15, [18.5721, 69.5151, 19.3479, 69.7849]];
        yield 'Longyearbyen' => [78.22, 15.65, 100, [11.2417, 77.3207, 20.0583, 79.1193]];
        yield 'knapp vor der Datumsgrenze' => [-18.14, 178.44, 100, [177.4937, -19.0393, 179.3863, -17.2407]];
        yield 'über die Datumsgrenze' => [-16.8, 179.99, 15, null];
        yield 'über die Datumsgrenze nach Westen' => [-16.8, -179.99, 15, null];
        yield 'Kartenrand' => [84.9, 0.0, 30, null];
        yield 'Pol' => [-90.0, 0.0, 15, null];
    }

    public function testChooseSeveralAndDropAgain(): void
    {
        $this->import([self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0), self::entry(2, 'Kiel', 'kiel', 54.3, 10.1), self::entry(3, 'Antibes', 'antibes', 0.0, 0.0)]);

        $crawler = $this->choose([1, 2, 3]);
        self::assertStringContainsString('2 Städte gewählt', $crawler->filter('.alert-success')->text());
        self::assertStringContainsString('Antibes nicht gewählt. criticalmass.in nennt für diese Stadt keine Koordinaten', $crawler->filter('.alert-danger')->text());
        self::assertSame(['hamburg' => self::VERSION, 'kiel' => self::VERSION], array_column($this->queue()->all(), 'version', 'area'));

        // Ohne Index arbeitet die Warteschlange nichts ab, das muss hier stehen.
        self::assertStringContainsString('app:tiles:index', $this->client->request('GET', '/admin')->filter('.alert-danger')->text());

        // Noch kein Archiv ist mit Index der normale Anfang, kein Alarm.
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('.alert-danger'));
        self::assertStringContainsString('noch kein Archiv', $crawler->filter('.areas')->text());
        self::assertStringContainsString('wartet', $crawler->filter('.note')->text());
        self::assertNotNull($crawler->selectButton('Alle veralteten aktualisieren (0)')->attr('disabled'));

        TileFixtures::copyTo($this->dir, ['city']);
        rename($this->dir . '/city.pmtiles', $this->dir . '/kiel.pmtiles');
        $sidecar = json_decode(file_get_contents($this->dir . '/city.json'), true);
        file_put_contents($this->dir . '/kiel.json', json_encode(['criticalmass' => ['id' => 2, 'slug' => 'kiel']] + $sidecar));
        unlink($this->dir . '/city.json');
        $crawler = $this->choose([2], 'Abwählen');
        self::assertStringContainsString('werden weiter ausgeliefert', $crawler->filter('.alert-success')->text());
        self::assertSame(['hamburg'], array_keys($this->queue()->all()), 'der wartende Auftrag ist weg');
        self::assertFileExists($this->dir . '/kiel.pmtiles');
        self::assertSame(['Kiel'], $this->names($this->client->request('GET', '/admin/cities?filter=dropped')));

        // Löschen nur mit Häkchen, und auch dann erst durch die Warteschlange.
        $form = $this->client->request('GET', '/admin/cities/2')->selectButton('Archiv löschen')->form();
        $this->client->submit($form);
        self::assertStringContainsString('Häkchen', $this->client->followRedirect()->filter('.alert-danger')->text());
        self::assertNull($this->queue()->find('kiel'));
        $form['confirm']->tick();
        $this->client->submit($form);
        self::assertSame(TileQueue::DELETE, $this->queue()->find('kiel')['action']);
        self::assertFileExists($this->dir . '/kiel.pmtiles');

        // Eine gewählte Stadt behält ihr Archiv.
        copy($this->dir . '/kiel.pmtiles', $this->dir . '/hamburg.pmtiles');
        $this->client->request('POST', '/admin/cities/1/delete-archive', ['_token' => $form['_token']->getValue(), 'confirm' => '1']);
        self::assertSame(TileQueue::EXTRACT, $this->queue()->find('hamburg')['action']);
    }

    public function testDeletingTheArchiveOfANeverChosenCityShowsTheJob(): void
    {
        $this->import([self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0), self::entry(2, 'Region', 'region', 53.55, 10.0)]);
        TileFixtures::copyTo($this->dir, ['region']);
        copy($this->dir . '/region.pmtiles', $this->dir . '/hamburg.pmtiles');
        file_put_contents($this->dir . '/hamburg.json', json_encode(['criticalmass' => ['id' => 1, 'slug' => 'hamburg']] + json_decode(file_get_contents($this->dir . '/region.json'), true)));

        $form = $this->client->request('GET', '/admin/cities/1')->selectButton('Archiv löschen')->form();
        $form['confirm']->tick();
        $this->client->submit($form);
        self::assertStringContainsString('wartet Löschen', $this->client->followRedirect()->filter('dl')->text());

        // Das Gebiet gleichen Namens gehört nicht der Stadt, sein Auftrag also auch nicht.
        $this->queue()->request('region', self::VERSION);
        self::assertStringNotContainsString('wartet', $this->client->request('GET', '/admin/cities/2')->filter('dl')->text());

        $rows = $this->client->request('GET', '/admin/cities')->filter('tbody tr');
        self::assertStringContainsString('wartet', $rows->eq(0)->text());
        self::assertStringNotContainsString('wartet', $rows->eq(1)->text());
    }

    #[TestWith([500_000, 15])]
    #[TestWith([500_001, 30])]
    #[TestWith([null, 15])]
    public function testDefaultRadius(?int $population, int $radius): void
    {
        $city = new TileCity(1, 'x', 0);
        $city->update(['name' => 'X', 'slug' => 'x', 'latitude' => 1.0, 'longitude' => 1.0, 'population' => $population, 'timezone' => null], 0);

        self::assertSame($radius, $city->getEffectiveRadius());
    }

    public function testTheCommandTellsCronWhetherItWorked(): void
    {
        $list = static fn (int $count): MockResponse => new MockResponse(json_encode(array_map(static fn (int $id): array => self::entry($id, "Stadt $id", "stadt-$id", 50.0, 10.0), range(1, $count))));
        $run = function (MockResponse $response, array $options = []): CommandTester {
            $tester = new CommandTester(new TilesCitiesCommand($this->importer($response)));
            $tester->execute($options);

            return $tester;
        };

        $tester = $run($list(5));
        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertSame(1, $run(new MockResponse('', ['http_code' => 503]))->getStatusCode());
        $tester = $run($list(1));
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('--force', $tester->getDisplay());
        // Ein Fehler in der Transaktion schließt den EntityManager; der nächste Aufruf wäre ein neuer Prozess.
        self::getContainer()->get('doctrine')->resetManager();
        $tester = $run($list(1), ['--force' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('4 known ones are missing', $tester->getDisplay());
    }

    public function testRadius(): void
    {
        $this->import([self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0, 1834244)]);
        $save = function (string $radius): Crawler {
            $this->client->submit($this->client->request('GET', '/admin/cities/1')->selectButton('Speichern')->form(['radius' => $radius]));

            return $this->client->followRedirect();
        };

        foreach (['4', '101', '-5', '1e1', '15.5', '9999', 'x'] as $wrong) {
            self::assertStringContainsString('zwischen 5 und 100', $save($wrong)->filter('.alert-danger')->text());
        }

        $save('20');
        self::assertSame(20, $this->city(1)->getRadius());
        self::assertSame([], $this->queue()->all(), 'nicht gewählt, also nichts auszuschneiden');

        $this->choose([1]);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE tile_job SET status = 'done'");
        $save('20');
        self::assertSame('done', $this->queue()->find('hamburg')['status'], 'nichts geändert');
        $save('');
        self::assertSame([null, 'waiting'], [$this->city(1)->getRadius(), $this->queue()->find('hamburg')['status']]);

        self::getContainer()->get(Connection::class)->executeStatement("UPDATE tile_job SET status = 'running'");
        self::assertStringContainsString('gerade in Arbeit', $save('40')->filter('.alert-warning')->text());
        self::assertNull($this->city(1)->getRadius());
    }

    public function testSearchAndPages(): void
    {
        $this->import([...array_map(static fn (int $id): array => self::entry($id, "Stadt $id", \sprintf('stadt-%03d', $id), 50.0, 10.0), range(1, 120)), self::entry(200, 'Öhringen', 'oehringen', 49.2, 9.5), self::entry(201, 'Rome', 'rome', 34.2, -85.1, null, 'America/New_York')]);

        $crawler = $this->client->request('GET', '/admin/cities');
        self::assertCount(50, $crawler->filter('tbody tr'));
        self::assertStringContainsString('Seite 1 von 3, 122 Städte', $crawler->text());
        self::assertSame('Öhringen', $this->names($crawler)[0]);
        $this->client->clickLink('Weiter');
        self::assertCount(22, $this->client->clickLink('Weiter')->filter('tbody tr'));

        foreach (['öhr' => ['Öhringen'], 'OEHRING' => ['Öhringen'], 'america rome' => ['Rome'], '%' => [], 'stadt-119' => ['Stadt 119']] as $query => $names) {
            self::assertSame($names, $this->names($this->client->request('GET', '/admin/cities', ['q' => $query])), $query);
        }

        // Nach dem Auswählen bleibt man, wo man war.
        $this->choose([119], from: '/admin/cities?q=stadt&page=3');
        self::assertSame('/admin/cities?q=stadt&filter=all&page=3', $this->client->getRequest()->getRequestUri());

        foreach (['page=-1', 'page=999', 'page=x', 'filter=quatsch', 'q=%ff'] as $query) {
            $this->client->request('GET', '/admin/cities?' . $query);
            self::assertResponseIsSuccessful($query);
        }

        $this->client->request('GET', '/admin/cities/999');
        self::assertResponseStatusCodeSame(404);
    }

    public function testRefreshButtons(): void
    {
        TileFixtures::copyTo($this->dir);
        file_put_contents($this->dir . '/city.json', json_encode(['source_version' => '20261220_080001_pt'] + json_decode(file_get_contents($this->dir . '/city.json'), true)));
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();

        $crawler = $this->client->request('GET', '/admin?sort=name');
        self::assertStringContainsString('Entlang eines Polygons ausgeschnitten', $crawler->filter('.note')->text(), 'city ist ein Polygon');
        self::assertSame(['region', 'world'], $crawler->filter('input[name=area]')->extract(['value']));

        $this->client->submit($crawler->filter('form:has(input[name=area][value=region])')->form());
        self::assertResponseRedirects('/admin?sort=name');
        self::assertSame(['waiting', self::VERSION], [$this->queue()->find('region')['status'], $this->queue()->find('region')['version']]);

        $form = $this->client->followRedirect()->selectButton('Alle veralteten aktualisieren (1)')->form();
        $this->client->submit($form);
        self::assertSame(['region', 'world'], array_keys($this->queue()->all()));

        // Letzter Fehler und stehende Warteschlange sind zu sehen.
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE tile_job SET status = 'failed', message = 'go-pmtiles <kaputt>', finished_at = 1 WHERE area = 'region'");
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE tile_job SET not_before = 1 WHERE area = 'world'");
        $text = $this->client->request('GET', '/admin')->filter('main')->text();
        self::assertStringContainsString('gescheitert Aktualisierung', $text);
        self::assertStringContainsString('go-pmtiles <kaputt>', $text);
        self::assertStringContainsString('Läuft app:tiles:work im Cron?', $text);

        $token = $crawler->filter('input[name=_token]')->attr('value');

        foreach (['../oben', 'a/b', '', "region\n", 'Region'] as $slug) {
            $this->client->request('POST', '/admin/areas/refresh', ['_token' => $token, 'area' => $slug]);
            self::assertResponseStatusCodeSame(400, $slug);
        }

        foreach (['city', 'gibtsnicht'] as $slug) {
            $this->client->request('POST', '/admin/areas/refresh', ['_token' => $token, 'area' => $slug]);
            self::assertNull($this->queue()->find($slug));
        }
    }

    public function testAFailedJobCanBeRequestedAgainWhileItWaits(): void
    {
        TileFixtures::copyTo($this->dir, ['region']);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $buttons = fn (): int => $this->client->request('GET', '/admin')->filter('input[name=area][value=region]')->count();

        $this->queue()->request('region', self::VERSION);
        self::assertSame(0, $buttons(), 'wartet auf den ersten Versuch');
        $this->queue()->next();
        self::assertSame(0, $buttons(), 'läuft');
        self::assertTrue($this->queue()->fail('region', 'kaputt'));
        self::assertSame(1, $buttons());

        $this->client->submit($this->client->getCrawler()->filter('form:has(input[value=region])')->form());
        $job = $this->queue()->find('region');
        self::assertSame([0, null], [(int) $job['attempts'], $job['message']]);
        self::assertLessThanOrEqual(time(), $job['not_before']);

        // Ein wartendes Löschen darf der Knopf nicht verdrängen.
        $this->queue()->request('region', null, TileQueue::DELETE);
        $this->queue()->next();
        $this->queue()->fail('region', 'kaputt');
        self::assertSame(0, $buttons());
    }

    public function testADroppedCityWithoutArchiveIsNotSaidToBeServed(): void
    {
        $this->import([self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0)]);
        $this->choose([1]);
        $this->choose([1], 'Abwählen');
        self::getContainer()->get(Connection::class)->executeStatement("INSERT INTO tile_request_count (day, area, zoom, requests, last_batch) VALUES (?, 'hamburg', 10, 3, 'x')", [gmdate('Y-m-d')]);
        $text = $this->client->request('GET', '/admin')->filter('main')->text();
        self::assertStringContainsString('entfernt', $text);
        self::assertStringNotContainsString('wird weiter ausgeliefert', $text);
    }

    /**
     * Ohne eingehängtes Verzeichnis sehen alle gewählten Städte aus, als fehlte ihr Archiv.
     */
    public function testNothingIsRequestedWithoutAnIndex(): void
    {
        $this->import([self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0)]);
        $this->choose([1]);
        $this->queue()->remove('hamburg');
        $form = $this->client->request('GET', '/admin')->selectButton('Alle veralteten aktualisieren (1)')->form();

        $this->client->submit($form);
        self::assertSame([], $this->queue()->all());

        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->client->submit($form);
        self::assertSame(['hamburg'], array_keys($this->queue()->all()));
    }

    public function testEveryActionNeedsPostAndTheCsrfToken(): void
    {
        $this->import([self::entry(1, 'Hamburg', 'hamburg', 53.55, 10.0)]);

        foreach (['/admin/areas/refresh', '/admin/areas/refresh-outdated', '/admin/cities/sync', '/admin/cities/choose', '/admin/cities/1/radius', '/admin/cities/1/delete-archive'] as $path) {
            foreach ([[], ['_token' => 'falsch']] as $token) {
                $this->client->request('POST', $path, $token + ['area' => 'hamburg', 'ids' => ['1'], 'radius' => '20', 'confirm' => '1']);
                self::assertResponseStatusCodeSame(403, $path);
            }

            $this->client->request('GET', $path);
            self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405], $path);
        }

        self::assertSame([], $this->queue()->all());
        self::assertNull($this->city(1)->isMirrored());
        self::assertNull($this->city(1)->getRadius());
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(mixed $id, string $name, string $slug, mixed $latitude, mixed $longitude, mixed $population = null, string $timezone = 'Europe/Berlin'): array
    {
        return ['id' => $id, 'main_slug' => ['id' => 5, 'slug' => $slug], 'name' => $name, 'latitude' => $latitude, 'longitude' => $longitude, 'timezone' => $timezone] + (null === $population ? [] : ['city_population' => $population]);
    }

    /**
     * @param list<mixed> $entries
     *
     * @return array{total: int, new: int, missing: int, skipped: int}
     */
    private function import(array $entries): array
    {
        return $this->importer(new MockResponse(json_encode($entries)))->import();
    }

    private function importer(MockResponse $response): CityImporter
    {
        $this->entityManager()->clear();

        return new CityImporter(new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requested[] = ['url' => $url, 'headers' => $options['headers']];

            return $response;
        }), self::getContainer()->get(TileCityRepository::class), $this->entityManager(), self::getContainer()->getParameter('tiles.city_list'));
    }

    /**
     * @param list<int> $ids
     */
    private function choose(array $ids, string $button = 'Spiegeln', string $from = '/admin/cities'): Crawler
    {
        $crawler = $this->client->request('GET', $from);
        $form = $crawler->selectButton($button)->form();

        foreach ($crawler->filter('input[name="ids[]"]')->extract(['value']) as $i => $id) {
            if (\in_array((int) $id, $ids, true)) {
                $form['ids'][$i]->tick();
            }
        }

        $this->client->submit($form);

        return $this->client->followRedirect();
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('tbody .name a')->each(static fn (Crawler $link): string => $link->text());
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function queue(): TileQueue
    {
        return new TileQueue(self::getContainer()->get(Connection::class));
    }

    private function city(int $id): TileCity
    {
        $this->entityManager()->clear();

        return $this->entityManager()->find(TileCity::class, $id);
    }

    /**
     * @return array<int, TileCity> in der Reihenfolge des Eintragens
     */
    private function all(): array
    {
        $cities = $this->entityManager()->getRepository(TileCity::class)->findAll();

        return array_replace(array_flip([1, 242, 3, 4, 5, 6, 7, 8]), array_combine(array_map(static fn (TileCity $city): int => $city->getId(), $cities), $cities));
    }
}
