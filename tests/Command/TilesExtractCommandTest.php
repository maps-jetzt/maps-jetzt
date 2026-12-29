<?php declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\TilesExtractCommand;
use App\Command\TilesLatestCommand;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\PmtilesReader;
use App\Service\Tiles\TileExtractor;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Tests\Tiles\FakeDisk;
use App\Tests\Tiles\TileFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * app:tiles:extract mit einem Skript anstelle von go-pmtiles (tests/Fixtures/tiles/fake-pmtiles).
 */
class TilesExtractCommandTest extends TestCase
{
    private const string FAKE_BINARY = TileFixtures::DIR . '/fake-pmtiles';
    private const string FILES_TXT = <<<'TXT'
        areas/monaco/20261227_080001_pt/tiles.pmtiles
        areas/planet/20261213_080001_pt/tiles.btrfs.gz
        areas/planet/20261213_080001_pt/tiles.pmtiles
        areas/planet/20261227_080001_pt/tiles.btrfs.gz
        areas/planet/20261227_080001_pt/tiles.pmtiles
        areas/planet/20261220_080001_pt/tiles.pmtiles
        areas/planet/20270103_080001_pt/tiles.btrfs.gz
        TXT;

    private string $dir;
    private string $sources;

    protected function setUp(): void
    {
        FakeDisk::install();
        $this->dir = TileFixtures::tempDir();
        $this->sources = TileFixtures::tempDir();

        foreach (['20261227_080001_pt' => 'city', '20261220_080001_pt' => 'region', 'fail' => 'city', 'truncated' => 'city', 'base' => 'world'] as $name => $slug) {
            mkdir($this->sources . '/' . $name);
            copy(TileFixtures::DIR . "/$slug.pmtiles", $this->sources . "/$name/tiles.pmtiles");
        }
    }

    protected function tearDown(): void
    {
        FakeDisk::$free = [];
        TileFixtures::removeDir($this->dir);
        TileFixtures::removeDir($this->sources);
    }

    public function testExtractInstallsArchiveSidecarAndIndex(): void
    {
        $source = $this->sources . '/20261227_080001_pt/tiles.pmtiles';
        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--name' => 'Stadt', '--maxzoom' => '14', '--source' => $source, '--criticalmass-id' => '7', '--criticalmass-slug' => 'hamburg']);

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertFileEquals(TileFixtures::DIR . '/city.pmtiles', $this->dir . '/city.pmtiles');

        // Was go-pmtiles zu sehen bekommt: Quelle, eine Datei im selben Verzeichnis, die Optionen.
        self::assertMatchesRegularExpression('#^fake-pmtiles extract ' . preg_quote($source, '#') . ' ' . preg_quote($this->dir, '#') . '/\.city\.[a-f0-9]{8}\.pmtiles\.tmp --bbox=9\.95,53\.5,10\.05,53\.56 --maxzoom=14$#m', $tester->getDisplay());

        $sidecar = json_decode(file_get_contents($this->dir . '/city.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertEqualsWithDelta(time(), strtotime($sidecar['extracted_at']), 5);
        unset($sidecar['extracted_at']);
        self::assertSame([
            'slug' => 'city',
            'name' => 'Stadt',
            'kind' => 'area',
            'bbox' => [9.95, 53.5, 10.05, 53.56],
            'minzoom' => 0,
            'maxzoom' => 14,
            'source' => $source,
            'source_version' => '20261227_080001_pt',
            'osm_date' => '2026-12-27',
            'region' => false,
            'criticalmass' => ['id' => 7, 'slug' => 'hamburg'],
            'file_size' => filesize(TileFixtures::DIR . '/city.pmtiles'),
            'tile_count' => 63,
        ], $sidecar);

        $index = new TileIndex($this->dir);
        self::assertSame(['city'], array_column($index->candidates(...TileFixtures::TILE_IN_BOTH), 'slug'));
        self::assertTrue($index->data()['areas'][0]['exact']);
        self::assertSame([], $this->leftovers());
    }

    public function testFailedExtractionKeepsThePreviousArchive(): void
    {
        $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();
        $archive = file_get_contents($this->dir . '/city.pmtiles');
        $sidecar = file_get_contents($this->dir . '/city.json');
        $index = file_get_contents($this->dir . '/' . TileIndex::FILE);

        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.9,53.4,10.1,53.6', '--source' => $this->sources . '/fail/tiles.pmtiles']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Verbindung abgebrochen', $tester->getDisplay());
        self::assertStringContainsString('code 3', $tester->getDisplay());
        self::assertSame($archive, file_get_contents($this->dir . '/city.pmtiles'));
        self::assertSame($sidecar, file_get_contents($this->dir . '/city.json'));
        self::assertSame($index, file_get_contents($this->dir . '/' . TileIndex::FILE));
        self::assertSame([], $this->leftovers());
        self::assertSame(63, new PmtilesReader($this->dir . '/city.pmtiles')->verify());
    }

    /**
     * go-pmtiles meldet Erfolg, das Archiv ist aber unvollständig: der Leser merkt es vor dem Umbenennen.
     */
    public function testIncompleteResultIsRejected(): void
    {
        $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();
        $archive = file_get_contents($this->dir . '/city.pmtiles');

        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/truncated/tiles.pmtiles']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame($archive, file_get_contents($this->dir . '/city.pmtiles'));
        self::assertSame([], $this->leftovers());
    }

    /**
     * Nach einem Signal oder Zeitlimit räumt der abgebrochene Lauf nicht mehr auf; das tut der nächste.
     */
    public function testLeftoversOfKilledRunsAreRemovedButRunningOnesAreNot(): void
    {
        $stale = [$this->dir . '/.city.0a1b2c3d.pmtiles.tmp', $this->dir . '/.anderswo.99887766.pmtiles.tmp', $this->dir . '/_index.php.0a1b2c3d.tmp'];
        $running = $this->dir . '/.region.4e5f6a7b.pmtiles.tmp';

        foreach ([...$stale, $running] as $file) {
            file_put_contents($file, 'halb');
        }

        foreach ($stale as $file) {
            touch($file, time() - 2 * 3600);
        }

        touch($running, time() - 600);
        clearstatcache();

        $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();

        self::assertSame(['.region.4e5f6a7b.pmtiles.tmp'], $this->leftovers());
        self::assertSame(63, new PmtilesReader($this->dir . '/city.pmtiles')->verify());
    }

    public function testNoIndexLeavesTheIndexToALaterRun(): void
    {
        $source = $this->sources . '/20261220_080001_pt/tiles.pmtiles';
        $this->extract(['slug' => 'region', '--bbox' => '9.8,53.4,10.2,53.6', '--source' => $source])->assertCommandIsSuccessful();
        $index = file_get_contents($this->dir . '/' . TileIndex::FILE);

        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles', '--no-index' => true]);

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertStringContainsString('run app:tiles:index', $tester->getDisplay());
        self::assertFileExists($this->dir . '/city.pmtiles');
        self::assertFileExists($this->dir . '/city.json');
        self::assertSame($index, file_get_contents($this->dir . '/' . TileIndex::FILE));

        // Der Lauf am Ende der Runde nimmt beide auf.
        self::assertSame(['city', 'region'], array_column(new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild()['areas'], 'slug'));
    }

    /**
     * Ausgeliefert werden die gepackten Bytes, wie sie im Archiv liegen: anderes kommt nicht hinein.
     */
    public function testResultWithUncompressedTilesIsRejected(): void
    {
        mkdir($this->sources . '/roh');
        // Byte 98 des Kopfes ist die Kompression der Kacheln: 1 = keine.
        file_put_contents($this->sources . '/roh/tiles.pmtiles', substr_replace(file_get_contents(TileFixtures::DIR . '/city.pmtiles'), "\x01", 98, 1));

        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/roh/tiles.pmtiles']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('gzip-compressed', $tester->getDisplay());
        self::assertSame([], $this->files());
    }

    public function testFirstFailedExtractionLeavesNothingBehind(): void
    {
        $tester = $this->extract(['slug' => 'neu', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/fail/tiles.pmtiles']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame([], $this->files());
    }

    public static function invalidSlugs(): array
    {
        return [['Hamburg'], ['ham_burg'], ['../oben'], ['a/b'], ['stadt.pmtiles'], [''], ["city\n"], ['_index']];
    }

    #[DataProvider('invalidSlugs')]
    public function testInvalidSlugIsRejectedBeforeAnythingRuns(string $slug): void
    {
        $tester = $this->extract(['slug' => $slug, '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringNotContainsString('fake-pmtiles', $tester->getDisplay());
        self::assertSame([], $this->files());
    }

    public static function invalidOptions(): array
    {
        return [
            'ohne Gebiet' => [[]],
            'drei Zahlen' => [['--bbox' => '9.95,53.5,10.05']],
            'Text' => [['--bbox' => 'a,b,c,d']],
            'verdreht' => [['--bbox' => '10.05,53.5,9.95,53.56']],
            'außerhalb' => [['--bbox' => '9.95,53.5,190,53.56']],
            'Art' => [['--bbox' => '9.95,53.5,10.05,53.56', '--kind' => 'stadt']],
            'Zoom' => [['--bbox' => '9.95,53.5,10.05,53.56', '--maxzoom' => '15']],
            'Zoom als Text' => [['--bbox' => '9.95,53.5,10.05,53.56', '--minzoom' => '-1']],
            'Region fehlt' => [['--region' => '/gibt/es/nicht.geojson']],
        ];
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsAreRejected(array $options): void
    {
        $tester = $this->extract(['slug' => 'city', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'] + $options);

        self::assertSame(2, $tester->getStatusCode());
        self::assertSame([], $this->files());
    }

    public function testRegionExtractIsMarkedAndTakesItsBoundsFromTheArchive(): void
    {
        $region = $this->sources . '/gebiet.geojson';
        file_put_contents($region, '{"type":"Polygon","coordinates":[[[9.95,53.5],[10.05,53.5],[10.0,53.56],[9.95,53.5]]]}');

        $tester = $this->extract(['slug' => 'city', '--region' => $region, '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles']);

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertStringContainsString('--region=' . $region, $tester->getDisplay());
        self::assertStringNotContainsString('--bbox', $tester->getDisplay());

        $sidecar = json_decode(file_get_contents($this->dir . '/city.json'), true);
        self::assertTrue($sidecar['region']);
        self::assertSame([9.95, 53.5, 10.05, 53.56], $sidecar['bbox']);
        self::assertNull($sidecar['criticalmass']);
        self::assertFalse(new TileIndex($this->dir)->data()['areas'][0]['exact']);
    }

    public function testBaseArchiveCoversTheWorldUpToZoomSeven(): void
    {
        $tester = $this->extract(['slug' => 'world', '--kind' => 'base', '--name' => 'Welt', '--source' => $this->sources . '/base/tiles.pmtiles']);

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertMatchesRegularExpression('#\.pmtiles\.tmp --maxzoom=7$#m', $tester->getDisplay());

        $sidecar = json_decode(file_get_contents($this->dir . '/world.json'), true);
        self::assertSame(['base', [-180, -85.0511287, 180, 85.0511287], null], [$sidecar['kind'], $sidecar['bbox'], $sidecar['source_version']]);
        self::assertSame('world', new TileIndex($this->dir)->data()['base']['slug']);
    }

    public function testSecondAreaJoinsTheIndex(): void
    {
        $this->extract(['slug' => 'region', '--bbox' => '9.8,53.4,10.2,53.6', '--source' => $this->sources . '/20261220_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();
        $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();

        self::assertSame(['city', 'region'], array_column(new TileIndex($this->dir)->candidates(...TileFixtures::TILE_IN_BOTH), 'slug'));
    }

    public function testMissingBinaryIsReported(): void
    {
        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'], binary: $this->sources . '/kein-pmtiles');

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('PMTILES_BINARY', $tester->getDisplay());
        self::assertSame([], $this->files());
    }

    public function testAFullDiskIsNoticedBeforeAnythingRuns(): void
    {
        $this->extract($input = ['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();
        $archive = file_get_contents($this->dir . '/city.pmtiles');
        $tester = $this->extract($input, diskReserve: \PHP_INT_MAX >> 1);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Not enough disk space', $tester->getDisplay());
        self::assertStringNotContainsString('fake-pmtiles', $tester->getDisplay());
        self::assertSame($archive, file_get_contents($this->dir . '/city.pmtiles'));
    }

    public function testTheOldArchiveCountsTowardsTheNeededSpace(): void
    {
        $this->extract($input = ['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();
        $size = filesize($this->dir . '/city.pmtiles');

        FakeDisk::$free = [1.1 * $size];
        self::assertStringContainsString('Not enough disk space', $this->extract($input)->getDisplay());
        FakeDisk::$free = [1.3 * $size];
        $this->extract($input)->assertCommandIsSuccessful();
    }

    public function testADiskFillingUpDuringTheExtractionStopsIt(): void
    {
        FakeDisk::$free = [2000.0, 500.0];
        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/hang/tiles.pmtiles'], diskReserve: 1000, silenceLimit: 5);

        self::assertStringContainsString('Not enough disk space', $tester->getDisplay());
        self::assertSame([], $this->files());
    }

    public function testAHangingBinaryIsStopped(): void
    {
        $started = time();
        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/hang/tiles.pmtiles'], silenceLimit: 1);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('was silent', $tester->getDisplay());
        self::assertLessThan(10, time() - $started);
        self::assertSame([], $this->files());
    }

    /**
     * Stirbt nur PHP, läuft go-pmtiles weiter – bei stockendem Download ohne Ende. Der nächste Lauf beendet es.
     */
    public function testAnOrphanedBinaryIsStoppedByTheNextRun(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            $extractor = new App\Service\Tiles\TileExtractor($argv[2], $argv[3], 0);
            $queue = $extractor->lock('.queue.lock');
            $extractor->extract($argv[4], ['slug' => 'city', 'name' => 'Stadt', 'kind' => 'area', 'bbox' => [9.95, 53.5, 10.05, 53.56], 'minzoom' => null, 'maxzoom' => null, 'criticalmass' => null], static function (string $text): void { echo $text; });
            PHP;
        $php = proc_open([\PHP_BINARY, '-r', $code, \dirname(__DIR__, 2) . '/vendor/autoload.php', $this->dir, self::FAKE_BINARY, $this->sources . '/hang/tiles.pmtiles'], [1 => ['pipe', 'w']], $pipes);
        // Die erste Ausgabe des Skripts: es läuft und schweigt ab jetzt.
        self::assertStringContainsString('fake-pmtiles', fgets($pipes[1]));
        usleep(200_000);
        proc_terminate($php, 9);
        proc_close($php);

        $extractor = new TileExtractor($this->dir, self::FAKE_BINARY, 0);
        self::assertNotNull($extractor->lock('.queue.lock'), 'die Warteschlange ist sofort wieder frei');
        // Das Skript ist durch "exec" zu "sleep" geworden und lebt noch.
        $orphan = (int) file_get_contents($this->dir . '/.pmtiles.lock');
        self::assertTrue(posix_kill($orphan, 0));

        $started = time();
        $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'])->assertCommandIsSuccessful();
        self::assertLessThan(5, time() - $started);
        self::assertFalse(posix_kill($orphan, 0));
    }

    public function testOnlyOneExtractionRunsAtATime(): void
    {
        $input = ['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/20261227_080001_pt/tiles.pmtiles'];
        // Ein fremder Lauf hält die Sperre noch gut eine Sekunde.
        $lock = fopen($this->dir . '/.extract.lock', 'c');
        flock($lock, \LOCK_EX);
        $other = proc_open(['sleep', '1.5'], [], $pipes);
        fclose($lock);

        $tester = $this->extract($input);
        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertStringStartsWith('Waiting for another extraction', $tester->getDisplay());
        self::assertFalse(proc_get_status($other)['running']);
        proc_close($other);

        // Und während des Ausschneidens kommt kein anderer an sie heran.
        $extractor = new TileExtractor($this->dir, self::FAKE_BINARY, 0);
        $seen = [];
        $extractor->extract($input['--source'], ['slug' => 'city', 'name' => 'Stadt', 'kind' => 'area', 'bbox' => [9.95, 53.5, 10.05, 53.56], 'minzoom' => null, 'maxzoom' => null, 'criticalmass' => null], static function () use ($extractor, &$seen): void {
            $seen[] = $extractor->lock('.extract.lock');
        });
        self::assertSame([null], array_unique($seen));
        self::assertNotNull($extractor->lock('.extract.lock'));
    }

    public function testArgumentsReachTheBinaryWithoutAShell(): void
    {
        // Als Shell-Zeichenkette würde das eine Datei anlegen; als Argument ist es nur ein seltsamer Name.
        $marker = $this->sources . '/shell-war-hier';
        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56', '--source' => $this->sources . '/fail/x; touch ' . $marker]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertFileDoesNotExist($marker);
    }

    public function testLatestSourceIsResolvedFromTheFileIndex(): void
    {
        $requested = [];
        $planet = new PlanetLocator(new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse(self::FILES_TXT);
        }), 'https://btrfs.example.test/files.txt', $this->dir);

        // Der neueste Stand mit fertigem PMTiles-Archiv; 20270103 hat erst das Btrfs-Abbild.
        self::assertSame('https://btrfs.example.test/areas/planet/20261227_080001_pt/tiles.pmtiles', $planet->latest());
        self::assertSame(['https://btrfs.example.test/files.txt'], $requested);

        // Der Stand bleibt für den Adminbereich liegen; der liest ihn ohne Netz.
        self::assertSame('20261227_080001_pt', $planet->lastKnown()['version']);
        self::assertEqualsWithDelta(time(), $planet->lastKnown()['checked_at'], 5);
        self::assertCount(1, $requested);

        $tester = new CommandTester(new TilesLatestCommand($planet));
        $tester->execute([]);
        self::assertSame("https://btrfs.example.test/areas/planet/20261227_080001_pt/tiles.pmtiles\n", $tester->getDisplay());
    }

    public function testExtractWithoutSourceAsksForTheLatestPlanet(): void
    {
        // Die aufgelöste Adresse gibt es nicht: das Skript scheitert am Kopieren, aber es wurde mit ihr gerufen.
        $tester = $this->extract(['slug' => 'city', '--bbox' => '9.95,53.5,10.05,53.56']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('fake-pmtiles extract https://btrfs.example.test/areas/planet/20261227_080001_pt/tiles.pmtiles ', $tester->getDisplay());
        self::assertSame([PlanetLocator::FILE], $this->leftovers());
    }

    public function testLatestStillAnswersWhenItCannotBeRemembered(): void
    {
        $planet = new PlanetLocator(new MockHttpClient(new MockResponse(self::FILES_TXT)), 'https://btrfs.example.test/files.txt', $this->dir . '/gibtsnicht');

        self::assertStringContainsString('20261227_080001_pt', $planet->latest());
        self::assertNull($planet->lastKnown());
    }

    public function testUnreachableFileIndexFailsCleanly(): void
    {
        $planet = new PlanetLocator(new MockHttpClient(new MockResponse('', ['http_code' => 500])), 'https://btrfs.example.test/files.txt', $this->dir);
        $tester = new CommandTester(new TilesLatestCommand($planet));

        self::assertSame(1, $tester->execute([]));
        self::assertNull($planet->lastKnown());

        $planet = new PlanetLocator(new MockHttpClient(new MockResponse("areas/monaco/20261227_080001_pt/tiles.pmtiles\n")), 'https://btrfs.example.test/files.txt', $this->dir);
        $this->expectException(\RuntimeException::class);
        $planet->latest();
    }

    private function extract(array $input, string $binary = self::FAKE_BINARY, int $diskReserve = 0, int $silenceLimit = 900): CommandTester
    {
        $command = new TilesExtractCommand(
            new TileIndexBuilder(new TileIndex($this->dir), $this->dir),
            new PlanetLocator(new MockHttpClient(new MockResponse(self::FILES_TXT)), 'https://btrfs.example.test/files.txt', $this->dir),
            new TileExtractor($this->dir, $binary, $diskReserve, $silenceLimit),
            'latest',
        );

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    /**
     * @return list<string> alles außer Archiven, Begleitdateien und Index
     */
    private function leftovers(): array
    {
        return array_values(array_filter(
            $this->files(),
            static fn (string $name): bool => 1 !== preg_match('/^([a-z0-9-]+\.(pmtiles|json)|_index\.php)$/', $name),
        ));
    }

    /**
     * @return list<string> alles im Verzeichnis außer den Sperrdateien, die immer liegen bleiben
     */
    private function files(): array
    {
        return array_values(array_diff(array_map(basename(...), glob($this->dir . '/{,.}[!.]*', \GLOB_BRACE) ?: []), ['.extract.lock', '.pmtiles.lock', '.queue.lock']));
    }
}
