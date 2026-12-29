<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Command\TilesRefreshCommand;
use App\Command\TilesWorkCommand;
use App\Entity\TileCity;
use App\Entity\TileJob;
use App\Entity\TileRequestCount;
use App\Repository\TileCityRepository;
use App\Service\Tiles\CityMirror;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileAreaOverview;
use App\Service\Tiles\TileAreaParameters;
use App\Service\Tiles\TileExtractor;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileQueue;
use App\Service\Tiles\TileStatistics;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Vom Auftrag bis zum Archiv: app:tiles:work und app:tiles:refresh mit einem Skript anstelle
 * von go-pmtiles, ohne Netz und auf einer SQLite-Datei.
 */
class TileQueueTest extends KernelTestCase
{
    private const string OLD = '20261220_080001_pt';
    private const string NEW = '20261227_080001_pt';

    private string $dir;
    private string $sources;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private TileQueue $queue;
    /** @var list<string> Stände in files.txt; null: OpenFreeMap antwortet nicht */
    private ?array $offered = [self::OLD, self::NEW];
    private int $lookups = 0;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        $this->sources = TileFixtures::tempDir();
        TileFixtures::setEnv(['TILES_DIR' => $this->dir, 'DATABASE_URL' => 'sqlite:///' . $this->sources . '/test.sqlite']);
        $this->connection = self::getContainer()->get(Connection::class);
        // Vor dem ersten Schreiben: nie versehentlich in die Datenbank des Projekts.
        self::assertInstanceOf(SQLitePlatform::class, $this->connection->getDatabasePlatform());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        new SchemaTool($this->entityManager)->createSchema(array_map($this->entityManager->getClassMetadata(...), [TileCity::class, TileJob::class, TileRequestCount::class]));
        $this->queue = new TileQueue($this->connection);

        foreach ([self::OLD => 'region', self::NEW => 'city'] as $version => $slug) {
            mkdir($this->sources . "/areas/planet/$version", recursive: true);
            copy(TileFixtures::DIR . "/$slug.pmtiles", $this->sources . "/areas/planet/$version/tiles.pmtiles");
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TileFixtures::restoreEnv();
        TileFixtures::removeDir($this->dir);
        TileFixtures::removeDir($this->sources);
    }

    public function testAChosenCityIsExtracted(): void
    {
        $city = $this->city(7, 'Hamburg', 'hamburg');
        $this->mirror()->choose([$city]);
        self::assertSame(['waiting', null], [$this->job('hamburg')['status'], $this->job('hamburg')['version']]);

        $tester = $this->work();

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertSame(['done', self::NEW, 1, null], [$this->job('hamburg')['status'], $this->job('hamburg')['version'], $this->job('hamburg')['attempts'], $this->job('hamburg')['message']]);
        $sidecar = json_decode(file_get_contents($this->dir . '/hamburg.json'), true);
        self::assertSame(['Hamburg', $city->bbox(), self::NEW, ['id' => 7, 'slug' => 'hamburg']], [$sidecar['name'], $sidecar['bbox'], $sidecar['source_version'], $sidecar['criticalmass']]);
        self::assertSame(['hamburg'], array_column(new TileIndex($this->dir)->data()['areas'], 'slug'));
        self::assertStringNotContainsString('fake-pmtiles', $tester->getDisplay(), 'Fortschritt nur mit -v');
        self::assertStringContainsString('--bbox=' . implode(',', $city->bbox()), $this->work(['hamburg'], OutputInterface::VERBOSITY_VERBOSE)->getDisplay());
    }

    public function testJobsOfOneRoundUseTheVersionTheyWereQueuedWith(): void
    {
        TileFixtures::copyTo($this->dir, ['region', 'world']);

        foreach (['region', 'world'] as $slug) {
            $this->queue->request($slug, self::OLD);
        }

        $this->work()->assertCommandIsSuccessful();

        self::assertSame([self::OLD, self::OLD], [$this->sidecar('region')['source_version'], $this->sidecar('world')['source_version']]);
        self::assertSame(1, $this->lookups, 'OpenFreeMap wird je Lauf einmal nach den Ständen gefragt');
    }

    public function testAVanishedVersionIsReplacedForTheWholeRound(): void
    {
        TileFixtures::copyTo($this->dir, ['region', 'world']);
        $this->offered = [self::NEW];

        foreach (['region', 'world'] as $slug) {
            $this->queue->request($slug, self::OLD);
        }

        $tester = $this->work();

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertStringContainsString(self::OLD . ' is no longer available', $tester->getDisplay());
        self::assertSame(1, substr_count($tester->getDisplay(), 'no longer available'));
        self::assertSame([self::NEW, self::NEW], [$this->sidecar('region')['source_version'], $this->sidecar('world')['source_version']]);
    }

    public function testNoAnswerFromOpenFreeMapCostsNoAttempt(): void
    {
        TileFixtures::copyTo($this->dir, ['region']);
        $this->queue->request('region', self::OLD);
        $this->offered = null;

        self::assertSame(Command::FAILURE, $this->work()->getStatusCode());
        self::assertSame(['waiting', 0], [$this->job('region')['status'], $this->job('region')['attempts']]);
        self::assertStringContainsString('Cannot look up', $this->job('region')['message']);

        $this->offered = [self::OLD];
        $this->work()->assertCommandIsSuccessful();
        self::assertSame('done', $this->job('region')['status']);
    }

    public function testFailuresAreRetriedLaterAndNotForever(): void
    {
        TileFixtures::copyTo($this->dir, ['region']);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $archive = file_get_contents($this->dir . '/region.pmtiles');
        file_put_contents($this->sources . '/areas/planet/' . self::NEW . '/tiles.pmtiles', 'kaputt');
        $this->queue->request('region', self::NEW);

        foreach ([[1, 'waiting', 600], [2, 'waiting', 3600], [3, 'failed', 0]] as [$attempts, $status, $delay]) {
            $tester = $this->work();
            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            $job = $this->job('region');
            self::assertSame([$attempts, $status], [$job['attempts'], $job['status']]);
            self::assertEqualsWithDelta(time() + $delay, $job['not_before'], 3);
            self::assertNotEmpty($job['message']);

            // Vor der Zeit geschieht nichts.
            self::assertSame(Command::SUCCESS, $this->work()->getStatusCode());
            self::assertSame($attempts, $this->job('region')['attempts']);
            $this->connection->executeStatement('UPDATE tile_job SET not_before = 0');
        }

        $this->work()->assertCommandIsSuccessful();
        self::assertSame(3, $this->job('region')['attempts']);
        self::assertSame($archive, file_get_contents($this->dir . '/region.pmtiles'));

        // Neu angefordert beginnt die Zählung von vorn.
        self::assertTrue($this->queue->request('region', self::OLD));
        $this->work()->assertCommandIsSuccessful();
        self::assertSame(['done', null], [$this->job('region')['status'], $this->job('region')['message']]);
    }

    public function testOneJobPerArea(): void
    {
        self::assertTrue($this->queue->request('region', self::OLD));
        self::assertTrue($this->queue->request('region', self::NEW));
        self::assertSame([self::NEW], array_column($this->queue->all(), 'version'));

        self::assertSame('region', $this->queue->next()['area']);
        self::assertFalse($this->queue->request('region', self::NEW), 'läuft gerade');
        $this->queue->cancel('region');
        self::assertSame('running', $this->job('region')['status']);
        self::assertNull($this->queue->next());

        $this->expectException(\InvalidArgumentException::class);
        $this->queue->request('../oben', self::NEW);
    }

    public function testAnAbandonedJobIsPickedUpAgainButNotForever(): void
    {
        TileFixtures::copyTo($this->dir, ['region', 'city']);
        $this->queue->request('region', self::OLD);
        $this->queue->next();

        $tester = $this->work();

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertStringContainsString('region: the previous run was aborted', $tester->getDisplay());
        self::assertSame(['done', 2], [$this->job('region')['status'], $this->job('region')['attempts']]);
        // Auch was der abgebrochene Lauf vorher fertig hatte, steht jetzt im Index.
        self::assertEqualsCanonicalizing(['city', 'region'], array_column(new TileIndex($this->dir)->data()['areas'], 'slug'));

        $this->queue->request('region', self::OLD);
        $this->queue->next();
        $this->connection->executeStatement('UPDATE tile_job SET attempts = 3');
        $this->work();
        self::assertSame(['failed', 'The run was aborted.'], [$this->job('region')['status'], $this->job('region')['message']]);
    }

    public function testASecondWorkerStepsAside(): void
    {
        TileFixtures::copyTo($this->dir, ['region']);
        $this->queue->request('region', self::OLD);
        $lock = new TileExtractor($this->dir, '')->lock('.queue.lock');

        $tester = $this->work();
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Another worker', $tester->getDisplay());
        self::assertSame('waiting', $this->job('region')['status']);

        fclose($lock);
        $this->work();
        self::assertSame('done', $this->job('region')['status']);
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('sidecars')]
    public function testAreasWithoutACityNeedACompleteSidecar(array $changes, ?string $error): void
    {
        TileFixtures::copyTo($this->dir, ['region']);
        file_put_contents($this->dir . '/region.json', json_encode($changes + $this->sidecar('region')));
        $this->queue->request('region', self::OLD);
        $tester = $this->work(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        if (null === $error) {
            $tester->assertCommandIsSuccessful($tester->getDisplay());
            self::assertStringContainsString(' --bbox=9.8,53.4,10.2,53.6 --minzoom=0 --maxzoom=14' . "\n", $tester->getDisplay());
            self::assertSame('Region', $this->sidecar('region')['name']);
        } else {
            self::assertSame(['failed', 1], [$this->job('region')['status'], $this->job('region')['attempts']], 'ein neuer Versuch änderte nichts');
            self::assertStringContainsString($error, $this->job('region')['message']);
            self::assertStringNotContainsString('fake-pmtiles', $tester->getDisplay());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     */
    public static function sidecars(): iterable
    {
        yield 'vollständig' => [[], null];
        yield 'Polygon' => [['region' => true], 'polygon'];
        yield 'Polygon unklar' => [['region' => null], 'lacks'];
        yield 'ohne Rechteck' => [['bbox' => null], 'lacks'];
        yield 'Rechteck verdreht' => [['bbox' => [10.2, 53.4, 9.8, 53.6]], 'lacks'];
        yield 'Rechteck als Text' => [['bbox' => ['9.8', '53.4', '10.2', '--region=/etc/passwd']], 'lacks'];
        yield 'Zoom' => [['maxzoom' => 15], 'lacks'];
        yield 'ohne Zoom' => [['minzoom' => null], 'lacks'];
        yield 'Art' => [['kind' => 'stadt'], 'lacks'];
    }

    public function testTheBaseArchiveIsRefreshedWithoutABoundingBox(): void
    {
        TileFixtures::copyTo($this->dir, ['world']);
        $this->queue->request('world', self::OLD);

        self::assertMatchesRegularExpression('#\.pmtiles\.tmp --minzoom=0 --maxzoom=5$#m', $this->work(verbosity: OutputInterface::VERBOSITY_VERBOSE)->getDisplay());
        self::assertSame('base', $this->sidecar('world')['kind']);
    }

    public function testRefreshQueuesWhatIsOutdated(): void
    {
        // city ist aktuell, region und world sind veraltet, polygon lässt sich nicht erneuern.
        TileFixtures::copyTo($this->dir);
        $this->copyArea('region', 'polygon', ['region' => true]);
        $this->copyArea('region', 'abgewaehlt');
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->city(1, 'Abgewählt', 'abgewaehlt', false);
        $this->city(2, 'Neu gewählt', 'neu-gewaehlt', true);
        $this->city(3, 'Nie gewählt', 'nie-gewaehlt');

        $tester = $this->refresh();

        $tester->assertCommandIsSuccessful($tester->getDisplay());
        self::assertStringContainsString('polygon is outdated but cannot be refreshed', $tester->getDisplay());
        self::assertEqualsCanonicalizing(['region', 'world', 'neu-gewaehlt'], array_keys($this->queue->all()));
        self::assertSame([self::NEW], array_values(array_unique(array_column($this->queue->all(), 'version'))));
        self::assertStringContainsString('0 areas queued', $this->refresh()->getDisplay(), 'nichts doppelt');
    }

    /**
     * Der leere Einhängepunkt sähe sonst aus wie lauter Städte, die noch auszuschneiden sind.
     */
    public function testNothingIsWrittenIntoAnUnmountedDirectory(): void
    {
        $this->mirror()->choose([$this->city(7, 'Hamburg', 'hamburg')]);
        $this->work()->assertCommandIsSuccessful();

        foreach (glob($this->dir . '/{,_}*', \GLOB_BRACE) as $file) {
            @unlink($file);
        }

        self::assertSame(Command::FAILURE, $this->refresh()->getStatusCode());
        $this->queue->request('region', self::OLD);
        $tester = $this->work();
        // Der einzige erledigte Auftrag war hamburg.
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Is it mounted?', $tester->getDisplay());
        self::assertSame('waiting', $this->job('region')['status']);
    }

    public function testDeletionLeavesNothingBehindUnlessTheCityWasChosenAgain(): void
    {
        $city = $this->city(7, 'Hamburg', 'hamburg');
        $this->mirror()->choose([$city]);
        $this->work();
        $this->queue->request('hamburg', null, TileQueue::DELETE);
        self::assertStringContainsString('not deleted', $this->work()->getDisplay());
        self::assertFileExists($this->dir . '/hamburg.pmtiles');

        $city = $this->entityManager->find(TileCity::class, 7);
        $this->mirror()->drop([$city]);
        $this->queue->request('hamburg', null, TileQueue::DELETE);
        $this->work()->assertCommandIsSuccessful();

        self::assertSame([], glob($this->dir . '/hamburg*'));
        self::assertSame([], new TileIndex($this->dir)->data()['areas']);
        self::assertSame([], $this->queue->all());
    }

    /**
     * Ein Archiv, das jemand auf der Kommandozeile unter demselben Namen ausgeschnitten hat, bleibt unangetastet.
     */
    public function testACityNeverTakesOverAForeignArchive(): void
    {
        $this->copyArea('region', 'world-city', ['criticalmass' => null]);
        $this->copyArea('region', 'hamburg', ['criticalmass' => ['id' => null, 'slug' => 'hamburg']]);
        $foreign = $this->city(8, 'Weltstadt', 'world-city');
        $own = $this->city(7, 'Hamburg', 'hamburg');

        self::assertFalse($this->mirror()->hasArchive($foreign));
        self::assertTrue($this->mirror()->hasArchive($own));
        $this->mirror()->choose([$foreign, $own]);

        self::assertSame(['world-city-8', 'hamburg'], [$foreign->getArea(), $own->getArea()]);
    }

    public function testMissingTablesAreExplained(): void
    {
        $this->connection->executeStatement('DROP TABLE tile_request_count');
        $this->connection->executeStatement('DROP TABLE tile_job');
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        foreach (['app:tiles:stats', 'app:tiles:work'] as $command) {
            $tester = new ApplicationTester($application);
            self::assertSame(1, $tester->run(['command' => $command]));
            self::assertStringContainsString('doctrine:migrations:migrate', $tester->getDisplay());
            self::assertStringNotContainsString('SQLSTATE', $tester->getDisplay());
        }
    }

    /**
     * @param list<string> $request vorher anzufordernde Gebiete
     */
    private function work(array $request = [], int $verbosity = OutputInterface::VERBOSITY_NORMAL): CommandTester
    {
        foreach ($request as $area) {
            $this->queue->request($area, null);
        }

        $builder = new TileIndexBuilder(new TileIndex($this->dir), $this->dir);
        $tester = new CommandTester(new TilesWorkCommand(
            $this->queue,
            new TileExtractor($this->dir, TileFixtures::DIR . '/fake-pmtiles', 0),
            new TileAreaParameters($builder),
            self::getContainer()->get(TileCityRepository::class),
            $this->planet(),
            $builder,
            $this->entityManager,
            $this->connection,
            $this->dir,
        ));
        $tester->execute([], ['verbosity' => $verbosity]);

        return $tester;
    }

    private function refresh(): CommandTester
    {
        $index = new TileIndex($this->dir);
        $builder = new TileIndexBuilder($index, $this->dir);
        $tester = new CommandTester(new TilesRefreshCommand(
            $this->planet(),
            new TileAreaOverview($index, $builder, new TileStatistics($this->connection), $this->planet(), self::getContainer()->get(TileCityRepository::class), $this->queue, new TileAreaParameters($builder), $this->dir),
            $this->queue,
        ));
        $tester->execute([]);

        return $tester;
    }

    private function mirror(): CityMirror
    {
        $index = new TileIndex($this->dir);

        return new CityMirror(self::getContainer()->get(TileCityRepository::class), $this->entityManager, $this->queue, $this->planet(), new TileIndexBuilder($index, $this->dir), $index);
    }

    /**
     * Die Stände liegen als Dateien neben der Liste; ihr Pfad ist zugleich die "Adresse".
     */
    private function planet(): PlanetLocator
    {
        return new PlanetLocator(new MockHttpClient(function (): MockResponse {
            ++$this->lookups;

            return null === $this->offered
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(implode("\n", array_map(static fn (string $version): string => "areas/planet/$version/tiles.pmtiles", $this->offered)));
        }), $this->sources . '/files.txt', $this->dir);
    }

    private function city(int $id, string $name, string $slug, ?bool $mirrored = null): TileCity
    {
        $city = new TileCity($id, $slug, 0);
        $city->update(['name' => $name, 'slug' => $slug, 'latitude' => 53.55, 'longitude' => 10.0, 'population' => null, 'timezone' => null], time());

        if (null !== $mirrored) {
            $city->mirror($slug);
        }

        if (false === $mirrored) {
            $city->drop();
        }

        $this->entityManager->persist($city);
        $this->entityManager->flush();

        return $city;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function copyArea(string $from, string $to, array $changes = []): void
    {
        copy(TileFixtures::DIR . "/$from.pmtiles", $this->dir . "/$to.pmtiles");
        file_put_contents($this->dir . "/$to.json", json_encode($changes + json_decode(file_get_contents(TileFixtures::DIR . "/$from.json"), true)));
    }

    /**
     * @return array<string, mixed>
     */
    private function sidecar(string $slug): array
    {
        return json_decode(file_get_contents($this->dir . "/$slug.json"), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function job(string $area): array
    {
        return $this->queue->find($area);
    }
}
