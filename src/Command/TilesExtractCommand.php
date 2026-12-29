<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\PmtilesReader;
use App\Service\Tiles\TileIndexBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Schneidet mit go-pmtiles ein Gebiet aus dem Planet-Archiv von OpenFreeMap.
 *
 * Das neue Archiv entsteht neben dem alten, wird geprüft und erst dann per
 * Umbenennen an dessen Stelle gesetzt: ein abgebrochener oder kaputter Download
 * lässt den bisherigen Stand unberührt, und Anfragen sehen nie eine halbe Datei.
 */
#[AsCommand(
    name: 'app:tiles:extract',
    description: 'Extract an area from the planet archive and add it to the tile mirror',
)]
class TilesExtractCommand extends Command
{
    private const array WORLD = [-180.0, -85.0511287, 180.0, 85.0511287];
    private const int BASE_MAXZOOM = 7;
    /** go-pmtiles schreibt laufend; eine so lange unberührte Zwischendatei gehört zu keinem Lauf mehr. */
    private const int STALE_AFTER = 3600;

    public function __construct(
        private readonly TileIndexBuilder $builder,
        private readonly PlanetLocator $planet,
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
        #[Autowire('%env(PMTILES_BINARY)%')]
        private readonly string $binary,
        #[Autowire('%env(TILES_SOURCE)%')]
        private readonly string $defaultSource,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Area identifier, also used as file name ([a-z0-9-]+)')
            ->addOption('bbox', null, InputOption::VALUE_REQUIRED, 'Bounding box: minLon,minLat,maxLon,maxLat')
            ->addOption('region', null, InputOption::VALUE_REQUIRED, 'GeoJSON file with a polygon, instead of (or in addition to) --bbox')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name (default: the slug)')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, '"area" or "base" (world-wide archive for the low zoom levels)', 'area')
            ->addOption('minzoom', null, InputOption::VALUE_REQUIRED, 'Minimum zoom level')
            ->addOption('maxzoom', null, InputOption::VALUE_REQUIRED, 'Maximum zoom level (default for "base": ' . self::BASE_MAXZOOM . ')')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Planet archive as URL or path, "latest" looks up the newest version (default: TILES_SOURCE)')
            ->addOption('criticalmass-id', null, InputOption::VALUE_REQUIRED, 'City id at criticalmass.in')
            ->addOption('criticalmass-slug', null, InputOption::VALUE_REQUIRED, 'City slug at criticalmass.in')
            ->addOption('no-index', null, InputOption::VALUE_NONE, 'Do not rebuild the index (for a batch of extractions: run app:tiles:index once at the end)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = (string) $input->getArgument('slug');
        $kind = (string) $input->getOption('kind');
        $region = $input->getOption('region');

        try {
            // Der Slug wird Dateiname: nichts durchlassen, was aus dem Verzeichnis herausführt.
            if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $slug)) {
                throw new \InvalidArgumentException('Invalid slug, allowed is [a-z0-9-]+: ' . $slug);
            }

            if (!\in_array($kind, ['area', 'base'], true)) {
                throw new \InvalidArgumentException('--kind must be "area" or "base".');
            }

            if (null !== $region && !is_file($region)) {
                throw new \InvalidArgumentException('--region: file not found: ' . $region);
            }

            $bbox = self::parseBbox($input->getOption('bbox'));

            if ('area' === $kind && null === $bbox && null === $region) {
                throw new \InvalidArgumentException('An area needs --bbox or --region.');
            }

            $zooms = [];

            foreach (['minzoom', 'maxzoom'] as $option) {
                $value = $input->getOption($option) ?? ('base' === $kind && 'maxzoom' === $option ? (string) self::BASE_MAXZOOM : null);

                if (null !== $value && (!ctype_digit($value) || (int) $value > 14)) {
                    throw new \InvalidArgumentException("--$option must be between 0 and 14.");
                }

                $zooms[$option] = $value;
            }
        } catch (\InvalidArgumentException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        $target = $this->dir . '/' . $slug . '.pmtiles';
        // Im selben Verzeichnis (Umbenennen bleibt atomar) und mit einer Endung, die der Index nicht einsammelt.
        $temporary = $this->dir . '/.' . $slug . '.' . bin2hex(random_bytes(4)) . '.pmtiles.tmp';

        try {
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
                throw new \RuntimeException('Cannot create tile directory: ' . $this->dir);
            }

            // Ein abgeschossener Lauf (Signal, Cron-Zeitlimit) kommt nicht mehr zum Aufräumen und
            // ließe sonst bis zu einer Archivgröße liegen – bei jedem Abbruch unter neuem Namen.
            foreach (glob($this->dir . '/{.,}*.tmp', \GLOB_BRACE) ?: [] as $leftover) {
                if (@filemtime($leftover) < time() - self::STALE_AFTER) {
                    @unlink($leftover);
                }
            }

            $source = (string) ($input->getOption('source') ?? $this->defaultSource);

            if ('' === $source || 'latest' === $source) {
                $source = $this->planet->latest();
                $output->writeln("Latest planet: <info>$source</info>");
            }

            // Als Liste an proc_open: kein Shell-Aufruf, also nichts zu maskieren.
            $command = [$this->binary, 'extract', $source, $temporary];

            foreach (['bbox' => null === $bbox ? null : implode(',', $bbox), 'region' => $region] + $zooms as $flag => $value) {
                if (null !== $value) {
                    $command[] = "--$flag=$value";
                }
            }

            $this->runBinary($command, $output);

            $reader = new PmtilesReader($temporary, useApcu: false);
            $header = $reader->header();
            $tiles = $reader->verify();

            if (PmtilesReader::TILE_TYPE_MVT !== $header['tileType'] || PmtilesReader::COMPRESSION_GZIP !== $header['tileCompression']) {
                throw new \RuntimeException('The result does not contain gzip-compressed vector tiles.');
            }

            $metadata = $reader->metadata();
            unset($reader);

            $sidecar = [
                'slug' => $slug,
                'name' => (string) ($input->getOption('name') ?? $slug),
                'kind' => $kind,
                'bbox' => $bbox ?? ('base' === $kind ? self::WORLD : [$header['minLon'], $header['minLat'], $header['maxLon'], $header['maxLat']]),
                'minzoom' => $header['minZoom'],
                'maxzoom' => $header['maxZoom'],
                'source' => $source,
                'source_version' => 1 === preg_match('#/(\d{8}_\d{6}_[a-z]+)/#', $source, $match) ? $match[1] : null,
                'osm_date' => $metadata['osm_date'] ?? null,
                'extracted_at' => date(\DATE_ATOM),
                // Polygon-Ausschnitt: im umschließenden Rechteck dürfen Kacheln fehlen.
                'region' => null !== $region,
                'criticalmass' => null === $input->getOption('criticalmass-id') && null === $input->getOption('criticalmass-slug') ? null : [
                    'id' => null === $input->getOption('criticalmass-id') ? null : (int) $input->getOption('criticalmass-id'),
                    'slug' => $input->getOption('criticalmass-slug'),
                ],
                'file_size' => filesize($temporary),
                'tile_count' => $tiles,
            ];

            if (!rename($temporary, $target)) {
                throw new \RuntimeException('Cannot move the new archive into place: ' . $target);
            }

            TileIndexBuilder::writeAtomically($this->dir . '/' . $slug . '.json', json_encode($sidecar, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n");
            // Jeder neue Index lässt im OPcache der Web-Prozesse den alten als Abfall zurück (bei 400
            // Gebieten 317 KB): eine Runde über alle Gebiete baut ihn besser einmal am Ende.
            $result = $input->getOption('no-index') ? null : $this->builder->rebuild();
        } catch (ExceptionInterface|\RuntimeException $exception) {
            @unlink($temporary);
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        foreach ($result['warnings'] ?? [] as $warning) {
            $output->writeln("<comment>$warning</comment>");
        }

        $output->writeln(\sprintf(
            '<info>%s: %d tiles, %.1f MB, version %s. %s</info>',
            $slug,
            $tiles,
            $sidecar['file_size'] / 1048576,
            $sidecar['source_version'] ?? 'unknown',
            null === $result ? 'Index not rebuilt, run app:tiles:index.' : \count($result['areas']) . ' archives in the index.',
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private static function parseBbox(?string $option): ?array
    {
        if (null === $option) {
            return null;
        }

        $parts = explode(',', $option);

        if (4 !== \count($parts) || $parts !== array_filter($parts, is_numeric(...))) {
            throw new \InvalidArgumentException('--bbox expects four numbers: minLon,minLat,maxLon,maxLat');
        }

        [$minLon, $minLat, $maxLon, $maxLat] = $bbox = array_map(floatval(...), $parts);

        if ($minLon >= $maxLon || $minLat >= $maxLat || $minLon < -180 || $maxLon > 180 || $minLat < -90 || $maxLat > 90) {
            throw new \InvalidArgumentException('--bbox is out of range or reversed: minLon,minLat,maxLon,maxLat');
        }

        return $bbox;
    }

    /**
     * @param list<string> $command
     */
    private function runBinary(array $command, OutputInterface $output): void
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot start go-pmtiles (PMTILES_BINARY): ' . $this->binary);
        }

        // Fortschritt von go-pmtiles unverändert durchreichen.
        while (!feof($pipes[1])) {
            $output->write((string) fread($pipes[1], 8192), false, OutputInterface::OUTPUT_RAW);
        }

        fclose($pipes[1]);
        $exitCode = proc_close($process);

        if (0 !== $exitCode) {
            throw new \RuntimeException(\sprintf('go-pmtiles exited with code %d, the previous archive stays in place.', $exitCode));
        }
    }
}
