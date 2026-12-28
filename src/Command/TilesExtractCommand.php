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
    description: 'Schneidet ein Gebiet aus dem Planet-Archiv und nimmt es in den Kachel-Spiegel auf',
)]
class TilesExtractCommand extends Command
{
    private const array WORLD = [-180.0, -85.0511287, 180.0, 85.0511287];
    private const int BASE_MAXZOOM = 7;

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
            ->addArgument('slug', InputArgument::REQUIRED, 'Kennung des Gebiets, zugleich Dateiname ([a-z0-9-]+)')
            ->addOption('bbox', null, InputOption::VALUE_REQUIRED, 'Rechteck: minLon,minLat,maxLon,maxLat')
            ->addOption('region', null, InputOption::VALUE_REQUIRED, 'GeoJSON-Datei mit Polygon statt (oder zusätzlich zu) --bbox')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Anzeigename (Vorgabe: der Slug)')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, '"area" oder "base" (weltweite Grundkarte der kleinen Zoomstufen)', 'area')
            ->addOption('minzoom', null, InputOption::VALUE_REQUIRED, 'Kleinste Zoomstufe')
            ->addOption('maxzoom', null, InputOption::VALUE_REQUIRED, 'Größte Zoomstufe (Vorgabe bei "base": ' . self::BASE_MAXZOOM . ')')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Planet-Archiv als URL oder Pfad, "latest" sucht den neuesten Stand (Vorgabe: TILES_SOURCE)')
            ->addOption('criticalmass-id', null, InputOption::VALUE_REQUIRED, 'ID der Stadt bei criticalmass.in')
            ->addOption('criticalmass-slug', null, InputOption::VALUE_REQUIRED, 'Slug der Stadt bei criticalmass.in');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = (string) $input->getArgument('slug');
        $kind = (string) $input->getOption('kind');
        $region = $input->getOption('region');

        try {
            // Der Slug wird Dateiname: nichts durchlassen, was aus dem Verzeichnis herausführt.
            if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $slug)) {
                throw new \InvalidArgumentException('Ungültiger Slug, erlaubt ist [a-z0-9-]+: ' . $slug);
            }

            if (!\in_array($kind, ['area', 'base'], true)) {
                throw new \InvalidArgumentException('--kind muss "area" oder "base" sein.');
            }

            if (null !== $region && !is_file($region)) {
                throw new \InvalidArgumentException('--region: Datei nicht gefunden: ' . $region);
            }

            $bbox = self::parseBbox($input->getOption('bbox'));

            if ('area' === $kind && null === $bbox && null === $region) {
                throw new \InvalidArgumentException('Ein Gebiet braucht --bbox oder --region.');
            }

            $zooms = [];

            foreach (['minzoom', 'maxzoom'] as $option) {
                $value = $input->getOption($option) ?? ('base' === $kind && 'maxzoom' === $option ? (string) self::BASE_MAXZOOM : null);

                if (null !== $value && (!ctype_digit($value) || (int) $value > 14)) {
                    throw new \InvalidArgumentException("--$option muss zwischen 0 und 14 liegen.");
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
                throw new \RuntimeException('Kachelverzeichnis lässt sich nicht anlegen: ' . $this->dir);
            }

            $source = (string) ($input->getOption('source') ?? $this->defaultSource);

            if ('' === $source || 'latest' === $source) {
                $source = $this->planet->latest();
                $output->writeln("Neuester Stand: <info>$source</info>");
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
                throw new \RuntimeException('Das Ergebnis enthält keine gzip-gepackten Vektorkacheln.');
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
                throw new \RuntimeException('Kann das neue Archiv nicht an seinen Platz schieben: ' . $target);
            }

            TileIndexBuilder::writeAtomically($this->dir . '/' . $slug . '.json', json_encode($sidecar, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n");
            $result = $this->builder->rebuild();
        } catch (ExceptionInterface|\RuntimeException $exception) {
            @unlink($temporary);
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        foreach ($result['warnings'] as $warning) {
            $output->writeln("<comment>$warning</comment>");
        }

        $output->writeln(\sprintf('<info>%s: %d Kacheln, %.1f MB, Stand %s. %d Archive im Index.</info>', $slug, $tiles, $sidecar['file_size'] / 1048576, $sidecar['source_version'] ?? 'unbekannt', \count($result['areas'])));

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
            throw new \InvalidArgumentException('--bbox erwartet vier Zahlen: minLon,minLat,maxLon,maxLat');
        }

        [$minLon, $minLat, $maxLon, $maxLat] = $bbox = array_map(floatval(...), $parts);

        if ($minLon >= $maxLon || $minLat >= $maxLat || $minLon < -180 || $maxLon > 180 || $minLat < -90 || $maxLat > 90) {
            throw new \InvalidArgumentException('--bbox liegt nicht auf der Erde oder ist verdreht: minLon,minLat,maxLon,maxLat');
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
            throw new \RuntimeException('go-pmtiles lässt sich nicht starten (PMTILES_BINARY): ' . $this->binary);
        }

        // Fortschritt von go-pmtiles unverändert durchreichen.
        while (!feof($pipes[1])) {
            $output->write((string) fread($pipes[1], 8192), false, OutputInterface::OUTPUT_RAW);
        }

        fclose($pipes[1]);
        $exitCode = proc_close($process);

        if (0 !== $exitCode) {
            throw new \RuntimeException(\sprintf('go-pmtiles endete mit Code %d, das bisherige Archiv bleibt.', $exitCode));
        }
    }
}
