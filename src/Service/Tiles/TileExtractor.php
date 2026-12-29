<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Schneidet mit go-pmtiles ein Gebiet aus einem Planet-Archiv und legt es ins Kachelverzeichnis.
 *
 * Das neue Archiv entsteht neben dem alten, wird geprüft und erst dann per
 * Umbenennen an dessen Stelle gesetzt: ein abgebrochener oder kaputter Download
 * lässt den bisherigen Stand unberührt, und Anfragen sehen nie eine halbe Datei.
 * Den Index baut der Aufrufer neu.
 */
final class TileExtractor
{
    public const int BASE_MAXZOOM = 7;
    public const array WORLD = [-180.0, -85.0511287, 180.0, 85.0511287];
    /** go-pmtiles schreibt laufend; eine so lange unberührte Zwischendatei gehört zu keinem Lauf mehr. */
    private const int STALE_AFTER = 3600;
    /** So viel bleibt auf dem Datenträger immer frei; Datenbank und Protokolle liegen oft auf demselben. */
    private const int DISK_RESERVE = 1 << 30;

    public function __construct(
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
        #[Autowire('%env(PMTILES_BINARY)%')]
        private readonly string $binary,
        private readonly int $diskReserve = self::DISK_RESERVE,
        /** go-pmtiles meldet ständig Fortschritt; so viele Sekunden Stille heißen, dass es hängt. */
        private readonly int $silenceLimit = 900,
    ) {
    }

    /**
     * @param array{slug: string, name: string, kind: string, bbox: ?list<float|int>, minzoom: ?int, maxzoom: ?int, criticalmass: ?array{id: ?int, slug: ?string}} $area
     * @param \Closure(string): mixed $progress bekommt die Ausgabe von go-pmtiles
     * @param string|null $region GeoJSON-Datei
     *
     * @return array<string, mixed> die neue Begleitdatei
     */
    public function extract(string $source, array $area, \Closure $progress, ?string $region = null): array
    {
        $slug = $area['slug'];
        $target = $this->path($slug, 'pmtiles');
        // Im selben Verzeichnis (Umbenennen bleibt atomar) und mit einer Endung, die der Index nicht einsammelt.
        $temporary = $this->dir . '/.' . $slug . '.' . bin2hex(random_bytes(4)) . '.pmtiles.tmp';
        // Immer nur ein Ausschnitt zugleich, auch neben der Warteschlange: OpenFreeMap stellt das Archiv kostenlos bereit.
        $lock = $this->lock('.extract.lock');

        if (null === $lock) {
            $progress("Waiting for another extraction to finish.\n");
            $lock = $this->lock('.extract.lock', wait: true);
        }

        try {
            $binaryLock = $this->stopOrphan();

            // Ein abgeschossener Lauf (Signal, Cron-Zeitlimit) kommt nicht mehr zum Aufräumen und
            // ließe sonst bis zu einer Archivgröße liegen – bei jedem Abbruch unter neuem Namen.
            foreach (glob($this->dir . '/{.,}*.tmp', \GLOB_BRACE) ?: [] as $leftover) {
                if (@filemtime($leftover) < time() - self::STALE_AFTER) {
                    @unlink($leftover);
                }
            }

            clearstatcache(true, $target);
            $this->assertDiskSpace(is_file($target) ? (int) (filesize($target) * 1.2) : 0);

            // Als Liste an proc_open: kein Shell-Aufruf, also nichts zu maskieren.
            $command = [$this->binary, 'extract', $source, $temporary];

            foreach (['bbox' => null === $area['bbox'] ? null : implode(',', $area['bbox']), 'region' => $region, 'minzoom' => $area['minzoom'], 'maxzoom' => $area['maxzoom']] as $flag => $value) {
                if (null !== $value) {
                    $command[] = "--$flag=$value";
                }
            }

            $this->runBinary($command, $progress, $binaryLock);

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
                'name' => $area['name'],
                'kind' => $area['kind'],
                'bbox' => $area['bbox'] ?? ('base' === $area['kind'] ? self::WORLD : [$header['minLon'], $header['minLat'], $header['maxLon'], $header['maxLat']]),
                'minzoom' => $header['minZoom'],
                'maxzoom' => $header['maxZoom'],
                'source' => $source,
                'source_version' => 1 === preg_match('#/(\d{8}_\d{6}_[a-z]+)/#', $source, $match) ? $match[1] : null,
                'osm_date' => $metadata['osm_date'] ?? null,
                'extracted_at' => date(\DATE_ATOM),
                // Polygon-Ausschnitt: im umschließenden Rechteck dürfen Kacheln fehlen.
                'region' => null !== $region,
                'criticalmass' => $area['criticalmass'],
                'file_size' => filesize($temporary),
                'tile_count' => $tiles,
            ];

            if (!rename($temporary, $target)) {
                throw new \RuntimeException('Cannot move the new archive into place: ' . $target);
            }

            TileIndexBuilder::writeAtomically($this->path($slug, 'json'), json_encode($sidecar, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n");

            return $sidecar;
        } finally {
            @unlink($temporary);

            if (isset($binaryLock)) {
                fclose($binaryLock);
            }

            fclose($lock);
        }
    }

    public function delete(string $slug): void
    {
        foreach (['pmtiles', 'json'] as $extension) {
            $file = $this->path($slug, $extension);
            clearstatcache(true, $file);

            if (is_file($file) && !@unlink($file)) {
                throw new \RuntimeException('Cannot delete: ' . $file);
            }
        }
    }

    /**
     * Gilt, solange der Prozess lebt und den Rückgabewert behält; nach einem Absturz ist die Sperre von selbst frei.
     * "e": go-pmtiles erbt sie nicht, denn es kann PHP überleben.
     *
     * @return resource|null null: jemand anders hat sie
     */
    public function lock(string $name, bool $wait = false)
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create tile directory: ' . $this->dir);
        }

        $lock = $this->open($name, 'ce');

        return flock($lock, $wait ? \LOCK_EX : \LOCK_EX | \LOCK_NB) ? $lock : null;
    }

    /**
     * Stirbt nur PHP, läuft go-pmtiles weiter: bis zu seiner nächsten Ausgabe, bei stockendem Download also ohne Ende.
     * Diese Sperre erbt es deshalb, und in der Datei steht seine Prozessnummer. Wer .extract.lock hat und
     * diese hier belegt findet, hat ein verwaistes vor sich, auf dessen Ergebnis niemand mehr wartet.
     *
     * @return resource die Sperre für das nächste go-pmtiles
     */
    private function stopOrphan()
    {
        $lock = $this->open('.pmtiles.lock', 'c+');

        for ($try = 0; !flock($lock, \LOCK_EX | \LOCK_NB); ++$try) {
            $pid = (int) stream_get_contents($lock, offset: 0);

            if (50 === $try) {
                throw new \RuntimeException(\sprintf('A go-pmtiles left over from an aborted run cannot be stopped, please do so by hand (process %d).', $pid));
            }

            if (0 === $try && $pid > 1 && \function_exists('posix_kill')) {
                posix_kill($pid, 9);
            }

            usleep(100_000);
        }

        ftruncate($lock, 0);

        return $lock;
    }

    /**
     * @return resource
     */
    private function open(string $name, string $mode)
    {
        return @fopen($this->dir . '/' . $name, $mode) ?: throw new \RuntimeException('Cannot write to: ' . $this->dir);
    }

    /**
     * @param array<mixed> $bbox
     */
    public static function isValidBbox(array $bbox): bool
    {
        if (!array_is_list($bbox) || 4 !== \count($bbox) || $bbox !== array_filter($bbox, static fn (mixed $value): bool => \is_int($value) || \is_float($value) && is_finite($value))) {
            return false;
        }

        [$minLon, $minLat, $maxLon, $maxLat] = $bbox;

        return $minLon < $maxLon && $minLat < $maxLat && $minLon >= -180 && $maxLon <= 180 && $minLat >= -90 && $maxLat <= 90;
    }

    /**
     * Der Slug wird Dateiname: nichts durchlassen, was aus dem Verzeichnis herausführt.
     */
    private function path(string $slug, string $extension): string
    {
        if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $slug)) {
            throw new \InvalidArgumentException('Invalid slug, allowed is [a-z0-9-]+: ' . $slug);
        }

        return $this->dir . '/' . $slug . '.' . $extension;
    }

    private function assertDiskSpace(int $needed = 0): void
    {
        $free = @disk_free_space($this->dir);

        if (false !== $free && $free < $needed + $this->diskReserve) {
            throw new \RuntimeException(\sprintf('Not enough disk space in %s: %d MB free, %d MB needed. The previous archive stays in place.', $this->dir, $free / 1048576, ($needed + $this->diskReserve) / 1048576));
        }
    }

    /**
     * @param list<string> $command
     * @param resource     $lock    siehe stopOrphan()
     */
    private function runBinary(array $command, \Closure $progress, $lock): void
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot start go-pmtiles (PMTILES_BINARY): ' . $this->binary);
        }

        fseek($lock, 0);
        fwrite($lock, (string) proc_get_status($process)['pid']);
        fflush($lock);
        stream_set_blocking($pipes[1], false);
        $tail = '';
        $heard = $checked = time();

        try {
            while (!feof($pipes[1])) {
                $read = [$pipes[1]];
                $write = $except = null;

                if (stream_select($read, $write, $except, 1) > 0 && '' !== $text = (string) fread($pipes[1], 8192)) {
                    $heard = time();
                    $tail = substr($tail . $text, -2000);
                    $progress($text);
                }

                if (time() - $heard >= $this->silenceLimit) {
                    throw new \RuntimeException(\sprintf('go-pmtiles was silent for %d seconds and was stopped, the previous archive stays in place.', $this->silenceLimit));
                }

                // Wie groß ein neues Gebiet wird, weiß vorher niemand: der Platz wird deshalb auch unterwegs geprüft.
                if (time() > $checked) {
                    $checked = time();
                    $this->assertDiskSpace();
                }
            }
        } catch (\Throwable $exception) {
            proc_terminate($process, 9);

            throw $exception;
        } finally {
            fclose($pipes[1]);
            $exitCode = proc_close($process);
        }

        if (0 !== $exitCode) {
            // Die letzte Zeile nennt meist den Grund; der Fortschrittsbalken davor überschreibt sich mit \r.
            $lines = preg_split('/[\r\n]+/', trim($tail));

            throw new \RuntimeException(\sprintf('go-pmtiles exited with code %d, the previous archive stays in place. %s', $exitCode, end($lines)));
        }
    }
}
