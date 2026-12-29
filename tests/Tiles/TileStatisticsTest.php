<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Entity\TileRequestCount;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileRequestImporter;
use App\Service\Tiles\TileRequestLog;
use App\Service\Tiles\TileStatistics;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Von der Zeile in der Datei bis zur Summe je Gebiet. Läuft auf einer SQLite-Datei:
 * das Upsert ist dort dasselbe wie in PostgreSQL, die Migration prüft dieser Test nicht.
 */
class TileStatisticsTest extends KernelTestCase
{
    private const string BATCH = '00112233445566aa';

    private string $dir;
    private string $stats;
    private Connection $connection;
    private TileRequestImporter $importer;
    private TileRequestLog $log;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        $this->stats = $this->dir . '/stats';
        TileFixtures::setEnv([
            'TILES_DIR' => $this->dir,
            'TILES_STATS_DIR' => $this->stats,
            'DATABASE_URL' => 'sqlite:///' . $this->dir . '/test.sqlite',
        ]);

        $this->connection = self::getContainer()->get(Connection::class);
        // Vor dem ersten Schreiben: nie versehentlich in die Datenbank des Projekts.
        self::assertInstanceOf(SQLitePlatform::class, $this->connection->getDatabasePlatform());
        $this->createTable();

        $this->importer = new TileRequestImporter($this->connection, $this->stats);
        $this->log = new TileRequestLog($this->stats);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TileFixtures::restoreEnv();
        TileFixtures::removeDir($this->dir);
    }

    public function testRequestsAreAddedUpPerDayAreaAndZoom(): void
    {
        $this->log->append('hamburg', 14);
        $this->log->append('hamburg', 14);
        $this->log->append('hamburg', 9);
        self::assertSame(['requests' => 3, 'skipped' => 0, 'full' => false], $this->importer->flush());

        $this->log->append('hamburg', 14);
        $this->log->append(TileRequestLog::UPSTREAM, 14);
        self::assertSame(2, $this->importer->flush()['requests']);

        $today = gmdate('Y-m-d');
        self::assertSame([[$today, '_upstream', 14, 1], [$today, 'hamburg', 9, 1], [$today, 'hamburg', 14, 3]], $this->rows());
        self::assertSame([], glob($this->stats . '/requests*'));
        self::assertSame(0, $this->importer->flush()['requests']);
    }

    public function testNothingToDoWithoutDirectory(): void
    {
        self::assertSame(['requests' => 0, 'skipped' => 0, 'full' => false], $this->importer->flush());
        self::assertDirectoryDoesNotExist($this->stats);
    }

    /**
     * Abbruch zwischen Commit und Löschen: die Datei ist beim nächsten Lauf noch da, aber schon eingerechnet.
     */
    public function testFileThatWasAlreadyCommittedIsNotCountedAgain(): void
    {
        mkdir($this->stats);
        $file = $this->stats . '/requests.' . self::BATCH . '.log';
        file_put_contents($file, $lines = "2026-12-28 14 hamburg\n2026-12-28 14 hamburg\n2026-12-28 9 berlin\n");
        $this->importer->flush();
        $before = $this->rows();

        file_put_contents($file, $lines);
        file_put_contents($this->stats . '/' . TileRequestLog::FILE, "2026-12-28 14 hamburg\n");
        $this->importer->flush();

        self::assertSame([['2026-12-28', 'berlin', 9, 1], ['2026-12-28', 'hamburg', 14, 2]], $before);
        self::assertSame([['2026-12-28', 'berlin', 9, 1], ['2026-12-28', 'hamburg', 14, 3]], $this->rows());
        self::assertSame([], glob($this->stats . '/requests*'));
    }

    public function testDatabaseOutageLosesNothingAndLeavesOneFileAside(): void
    {
        $this->connection->executeStatement('DROP TABLE tile_request_count');
        $this->log->append('hamburg', 14);

        for ($run = 0; $run < 3; ++$run) {
            try {
                $this->importer->flush();
                self::fail('Ohne Tabelle muss der Import scheitern.');
            } catch (\Doctrine\DBAL\Exception) {
            }

            $this->log->append('hamburg', 14);
        }

        // Neue Zeilen sammeln sich in der einen aktiven Datei, für die die Größengrenze gilt.
        self::assertCount(1, glob($this->stats . '/requests.*.log'));

        $this->createTable();
        self::assertSame(4, $this->importer->flush()['requests']);
        self::assertSame([[gmdate('Y-m-d'), 'hamburg', 14, 4]], $this->rows());
    }

    /**
     * Wer die Datei vor dem Umbenennen geöffnet hat, darf nach dem Lesen nicht mehr hineinschreiben.
     */
    public function testNobodyWritesIntoAFileThatWasRead(): void
    {
        $this->connection->executeStatement('DROP TABLE tile_request_count');
        $this->log->append('hamburg', 14);

        try {
            $this->importer->flush();
            self::fail('Ohne Tabelle muss der Import scheitern.');
        } catch (\Doctrine\DBAL\Exception) {
        }

        [$sealed] = glob($this->stats . '/requests.*.log');
        // Als Pfad der aktiven Datei: genau die Sicht eines Prozesses, der noch die alte offen hat.
        rename($sealed, $this->stats . '/' . TileRequestLog::FILE);
        $this->log->append('hamburg', 14);

        self::assertSame(22, filesize($this->stats . '/' . TileRequestLog::FILE));
    }

    /**
     * "chmod -R 775 var" ist bei Symfony üblich und darf nicht wie das Siegel des Imports wirken.
     */
    public function testOrdinaryPermissionChangesDoNotStopCounting(): void
    {
        $file = $this->stats . '/' . TileRequestLog::FILE;
        $this->log->append('hamburg', 14);

        foreach ([0600, 0644, 0664, 0755, 0775, 0777] as $mode) {
            chmod($file, $mode);
            $this->log->append('hamburg', 14);
        }

        self::assertSame(7, $this->importer->flush()['requests']);
    }

    public function testLeftoverFileIsFoundWhateverTheDirectoryIsCalled(): void
    {
        $stats = $this->dir . '/stats[1]*{a,b}';
        mkdir($stats);
        file_put_contents($stats . '/requests.' . self::BATCH . '.log', "2026-12-28 14 hamburg\n");

        self::assertSame(1, new TileRequestImporter($this->connection, $stats)->flush()['requests']);
        self::assertSame(['.', '..', 'flush.lock'], scandir($stats));
    }

    public function testFailureInTheMiddleOfAFileRollsEverythingBack(): void
    {
        $this->connection->executeStatement("CREATE TRIGGER fail BEFORE INSERT ON tile_request_count WHEN NEW.area = 'berlin' BEGIN SELECT RAISE(ABORT, 'voll'); END");
        $this->log->append('hamburg', 14);
        $this->log->append('berlin', 14);

        try {
            $this->importer->flush();
            self::fail('Der Trigger muss den Import abbrechen.');
        } catch (\Doctrine\DBAL\Exception) {
        }

        self::assertSame([], $this->rows());

        $this->connection->executeStatement('DROP TRIGGER fail');
        $this->importer->flush();
        self::assertSame([1, 1], array_column($this->rows(), 3));
    }

    public function testSecondFlushStepsAside(): void
    {
        $this->log->append('hamburg', 14);
        $lock = fopen($this->stats . '/flush.lock', 'c');
        flock($lock, \LOCK_EX);

        self::assertNull($this->importer->flush());
        self::assertFileExists($this->stats . '/' . TileRequestLog::FILE);

        fclose($lock);
        self::assertSame(1, $this->importer->flush()['requests']);
    }

    public function testCorruptLinesAreSkipped(): void
    {
        mkdir($this->stats);
        file_put_contents($this->stats . '/' . TileRequestLog::FILE, implode("\n", [
            '2026-12-28 14 hamburg',
            '',
            '2026-12-28 1' . '2026-12-28 14 hamburg',
            '2026-13-45 14 hamburg',
            '2026-12-28 14 Ham/burg',
            '2026-12-28 14 ' . str_repeat('a', 300),
            '2026-12-28 04 hamburg',
            '2026-12-28 4 hamburg',
            '2026-12-28 14 abgeschni',
        ]));
        file_put_contents($this->stats . '/' . TileRequestLog::FILE, str_repeat("\0", 2000), \FILE_APPEND);

        $result = $this->importer->flush();

        self::assertSame(3, $result['requests']);
        self::assertGreaterThan(5, $result['skipped']);
        self::assertSame([['2026-12-28', 'hamburg', 4, 2], ['2026-12-28', 'hamburg', 14, 1]], $this->rows());
    }

    public function testLogStopsGrowingAtItsLimit(): void
    {
        $log = new TileRequestLog($this->stats, 50);

        for ($i = 0; $i < 10; ++$i) {
            $log->append('hamburg', 14);
        }

        // Zeilen zu 22 Byte: die dritte beginnt noch unter der Grenze.
        self::assertSame(66, filesize($this->stats . '/' . TileRequestLog::FILE));
    }

    public function testFlushReportsAFullLog(): void
    {
        mkdir($this->stats);
        $handle = fopen($this->stats . '/' . TileRequestLog::FILE, 'w');
        ftruncate($handle, TileRequestLog::MAX_BYTES);
        fclose($handle);

        self::assertTrue($this->importer->flush()['full']);
    }

    /**
     * Mehrere Prozesse schreiben, während die Datei laufend weggedreht wird.
     */
    public function testNoLineIsLostOrCountedTwiceUnderConcurrentWriters(): void
    {
        $script = \sprintf(
            'require %s; $log = new %s(%s); for ($i = 0; $i < 3000; ++$i) { $log->append("hamburg", 14); }',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            TileRequestLog::class,
            var_export($this->stats, true),
        );
        $writers = [];

        for ($i = 0; $i < 4; ++$i) {
            $writers[] = proc_open([\PHP_BINARY, '-r', $script], [], $pipes);
        }

        $flushes = 0;

        do {
            $running = array_filter($writers, static fn ($writer): bool => proc_get_status($writer)['running']);
            $flushes += (int) ($this->importer->flush()['requests'] > 0);
        } while ([] !== $running);

        self::assertGreaterThan(1, $flushes, 'sonst hat sich nichts überschnitten');
        self::assertSame(12000, array_sum(array_column($this->rows(), 3)));
    }

    public function testTotalsCoverThePeriodIncludingToday(): void
    {
        $this->insert(0, 'hamburg', 14, 5);
        $this->insert(6, 'hamburg', 9, 10);
        $this->insert(7, 'hamburg', 14, 100);
        $this->insert(29, 'berlin', 14, 1000);
        $this->insert(30, 'berlin', 14, 10000);
        $this->insert(1, TileRequestLog::UPSTREAM, 14, 7);

        $statistics = new TileStatistics($this->connection);

        self::assertSame(['hamburg' => 15, '_upstream' => 7], $statistics->totals(7));
        self::assertSame(['berlin' => 1000, 'hamburg' => 115, '_upstream' => 7], $statistics->totals(30));
        self::assertSame(['_upstream' => [14 => 7], 'hamburg' => [9 => 10, 14 => 5]], $statistics->totalsByZoom(7));
    }

    public function testCommandsFlushAndShowTheNumbers(): void
    {
        TileFixtures::copyTo($this->dir);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->log->append('city', 14);
        $this->log->append('city', 12);
        $this->log->append(TileRequestLog::UPSTREAM, 14);
        $this->insert(10, 'geloescht', 14, 40);

        $application = new Application(self::$kernel);
        $flush = new CommandTester($application->find('app:tiles:stats-flush'));
        self::assertSame(0, $flush->execute([]));
        self::assertStringContainsString('3 requests counted.', $flush->getDisplay());

        $stats = new CommandTester($application->find('app:tiles:stats'));
        self::assertSame(0, $stats->execute([]));
        // Auch entfernte Gebiete und solche ohne Anfragen stehen da, Umleitungen getrennt am Ende.
        self::assertMatchesRegularExpression('/geloescht +\| all +\| 0 +\| 40 .*city +\| all +\| 2 +\| 2 .*region +\| all +\| 0 +\| 0 .*redirected \(no local tile\) +\| all +\| 1 +\| 1 /s', $stats->getDisplay());

        $stats->execute(['--zoom' => true]);
        self::assertMatchesRegularExpression('/city +\| all +\| 2 +\| 2 +\|\R\| +\| 12 +\| 1 +\| 1 +\|\R\| +\| 14 +\| 1 +\| 1 /', $stats->getDisplay());
    }

    public function testFlushCommandFailsLoudlyWithoutDatabase(): void
    {
        $this->connection->executeStatement('DROP TABLE tile_request_count');
        $this->log->append('city', 14);

        $flush = new CommandTester(new Application(self::$kernel)->find('app:tiles:stats-flush'));

        self::assertSame(1, $flush->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('next run will retry', $flush->getErrorOutput());
        self::assertSame('', $flush->getDisplay());
    }

    /**
     * Im Cron geht die Standardausgabe nach /dev/null; nur was auf stderr steht, wird zur Mail.
     */
    public function testFlushCommandWarnsOnStderrOnly(): void
    {
        mkdir($this->stats);
        $file = $this->stats . '/' . TileRequestLog::FILE;
        file_put_contents($file, "2026-12-28 14 hamburg\nkaputt\n");
        $handle = fopen($file, 'r+');
        ftruncate($handle, TileRequestLog::MAX_BYTES);
        fclose($handle);

        $flush = new CommandTester(new Application(self::$kernel)->find('app:tiles:stats-flush'));

        self::assertSame(0, $flush->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('unreadable lines skipped', $flush->getErrorOutput());
        self::assertStringContainsString('size limit', $flush->getErrorOutput());
        self::assertSame("1 requests counted.\n", $flush->getDisplay(true));

        // Ohne Auffälligkeiten bleibt stderr leer, sonst käme alle fünf Minuten eine Mail.
        $flush->execute([], ['capture_stderr_separately' => true]);
        self::assertSame('', $flush->getErrorOutput());

        $lock = fopen($this->stats . '/flush.lock', 'c');
        flock($lock, \LOCK_EX);
        self::assertSame(0, $flush->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('still running', $flush->getErrorOutput());
        fclose($lock);
    }

    private function createTable(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        new SchemaTool($entityManager)->createSchema([$entityManager->getClassMetadata(TileRequestCount::class)]);
    }

    private function insert(int $daysAgo, string $area, int $zoom, int $requests): void
    {
        $this->connection->insert('tile_request_count', [
            'day' => gmdate('Y-m-d', time() - $daysAgo * 86400), 'area' => $area, 'zoom' => $zoom, 'requests' => $requests, 'last_batch' => self::BATCH,
        ]);
    }

    /**
     * @return list<array{0: string, 1: string, 2: int, 3: int}>
     */
    private function rows(): array
    {
        return $this->connection->fetchAllNumeric('SELECT day, area, zoom, requests FROM tile_request_count ORDER BY day, area, zoom');
    }
}
