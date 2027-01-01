<?php declare(strict_types=1);

namespace App\Command;

use App\Repository\TileCityRepository;
use App\Service\Tiles\CityMirror;
use App\Service\Tiles\PlanetListUnusable;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileAreaNotRefreshable;
use App\Service\Tiles\TileAreaParameters;
use App\Service\Tiles\TileExtractor;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileQueue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Gehört in den Cron (jede Minute), als der Benutzer, der ins Kachelverzeichnis schreiben darf. Arbeitet
 * die Aufträge nacheinander ab und endet, wenn keiner mehr fällig ist. Ein zweiter Lauf tritt zurück.
 */
#[AsCommand(
    name: 'app:tiles:work',
    description: 'Work off the queue of areas to extract or delete, one after the other',
)]
class TilesWorkCommand extends Command
{
    /** Liegt im Kachelverzeichnis, solange der Index nicht alles kennt, was erledigt ist: auch ein Absturz ändert daran nichts. */
    public const string UNINDEXED = '.unindexed';
    /** Jeder neue Index kostet die Web-Prozesse etwas Speicher (siehe README): in einer langen Runde nicht nach jedem Gebiet. */
    private const int INDEX_INTERVAL = 600;

    /** @var list<string> Stände, die es bei OpenFreeMap gibt; leer: noch nicht gefragt */
    private array $versions = [];

    public function __construct(
        private readonly TileQueue $queue,
        private readonly TileExtractor $extractor,
        private readonly TileAreaParameters $parameters,
        private readonly TileCityRepository $cities,
        private readonly CityMirror $mirror,
        private readonly PlanetLocator $planet,
        private readonly TileIndexBuilder $builder,
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Ist das Verzeichnis nicht eingehängt, liefe sonst der Datenträger darunter voll. Ob es schon einmal
        // Archive gab, weiß die Datenbank nicht sicher; auf einem neuen Server entsteht der Index mit der Weltkarte.
        if (!is_file($this->dir . '/' . TileIndex::FILE)) {
            $output->writeln(\sprintf('<error>There is no index in %s. Is it mounted? If it really is new or empty, run app:tiles:index first.</error>', $this->dir));

            return Command::FAILURE;
        }

        $lock = $this->extractor->lock('.queue.lock');

        if (null === $lock) {
            $output->writeln('Another worker is still running.');

            return Command::SUCCESS;
        }

        try {
            return $this->work($output);
        } catch (ExceptionInterface|PlanetListUnusable $exception) {
            $output->writeln('<error>Cannot look up the planet versions, the next run will retry: ' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        } finally {
            fclose($lock);
        }
    }

    private function work(OutputInterface $output): int
    {
        $this->versions = [];
        $failed = false;
        $indexedAt = 0;

        // Der abgebrochene Lauf kann vor seinem Ende schon Archive ersetzt haben.
        foreach ($this->queue->recover() as $area) {
            $output->writeln("<comment>$area: the previous run was aborted.</comment>");
            $this->markUnindexed();
        }

        try {
            while (null !== $job = $this->queue->next()) {
                $slug = (string) $job['area'];
                $output->writeln(\sprintf('%s %s: %s, attempt %d of %d', date('Y-m-d H:i:s'), $slug, $job['action'], $job['attempts'], TileQueue::MAX_ATTEMPTS));

                try {
                    if (TileQueue::DELETE === $job['action']) {
                        $this->delete($slug, $output);
                        $indexedAt = 0;
                    } else {
                        $this->extract($slug, $job['version'], $output);
                    }
                } catch (TileAreaNotRefreshable $exception) {
                    $failed = true;
                    $this->queue->fail($slug, $exception->getMessage(), retry: false);
                    $output->writeln("<error>$slug: {$exception->getMessage()}</error>");
                } catch (\RuntimeException $exception) {
                    if ($exception instanceof ExceptionInterface || $exception instanceof PlanetListUnusable) {
                        $this->queue->release($slug, 'Cannot look up the planet versions: ' . $exception->getMessage());

                        throw $exception;
                    }

                    $failed = true;
                    $retry = $this->queue->fail($slug, $exception->getMessage());
                    $output->writeln(\sprintf('<error>%s: %s %s</error>', $slug, $exception->getMessage(), $retry ? 'Will be retried later.' : 'No further attempt.'));
                }

                if (time() - $indexedAt >= self::INDEX_INTERVAL && $this->rebuildIndex($output)) {
                    $indexedAt = time();
                }
            }
        } finally {
            $this->rebuildIndex($output);
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function extract(string $slug, ?string $version, OutputInterface $output): void
    {
        // Ein langer Lauf soll Änderungen aus dem Adminbereich mitbekommen.
        $this->entityManager->clear();
        $area = $this->parameters->resolve($slug, $this->cities->findOneBy(['area' => $slug]));

        // Frisch nachfragen, bevor ein Stand als verschwunden gilt: er kann auch neuer sein als die Liste.
        if (!\in_array($version, $this->versions, true)) {
            $this->versions = $this->planet->versions();
        }

        if (!\in_array($version, $this->versions, true)) {
            $newest = $this->versions[0];
            $this->queue->replaceVersion($version, $newest);

            if (null !== $version) {
                $output->writeln("<comment>Planet version $version is no longer available, the remaining areas of this round use $newest.</comment>");
            }

            $version = $newest;
        }

        // Das Ausschneiden kann lange dauern; eine so lange stille Verbindung kappt mancher Server. Die nächste Abfrage öffnet sie wieder.
        $this->connection->close();
        $sidecar = $this->extractor->extract($this->planet->url($version), $area, static function (string $text) use ($output): void {
            // Der Fortschrittsbalken schreibt viele Male je Sekunde: nichts für das Protokoll eines Cronjobs.
            if ($output->isVerbose()) {
                $output->write($text, false, OutputInterface::OUTPUT_RAW);
            }
        });
        $this->markUnindexed();
        $this->queue->finish($slug);
        $output->writeln(\sprintf('<info>%s: %d tiles, %.1f MB, version %s.</info>', $slug, $sidecar['tile_count'], $sidecar['file_size'] / 1048576, $version));
    }

    private function delete(string $slug, OutputInterface $output): void
    {
        $this->entityManager->clear();
        $city = $this->cities->findOneBy(['area' => $slug]);

        if (true === $city?->isMirrored()) {
            // Seit dem Auftrag wieder gewählt.
            $output->writeln("<comment>$slug: mirrored again, not deleted.</comment>");
        } elseif (null !== $city && $this->mirror->isReplacedByForeign($city)) {
            // Seit dem Auftrag hat jemand unter dieser Kennung etwas anderes ausgeschnitten.
            $output->writeln("<comment>$slug: the archive no longer belongs to the city, not deleted.</comment>");
        } else {
            $this->markUnindexed();
            $this->extractor->delete($slug);
            $output->writeln("<info>$slug: deleted.</info>");
        }

        $this->queue->remove($slug);
    }

    private function markUnindexed(): void
    {
        if (!@touch($this->dir . '/' . self::UNINDEXED)) {
            throw new \RuntimeException('Cannot write to: ' . $this->dir);
        }
    }

    /**
     * @return bool false: der Index kennt schon alles
     */
    private function rebuildIndex(OutputInterface $output): bool
    {
        if (!file_exists($this->dir . '/' . self::UNINDEXED)) {
            return false;
        }

        foreach ($this->builder->rebuild()['warnings'] as $warning) {
            $output->writeln("<comment>$warning</comment>");
        }

        @unlink($this->dir . '/' . self::UNINDEXED);

        return true;
    }
}
