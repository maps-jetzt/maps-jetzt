<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Welche Archive kommen für eine Kachel in Frage?
 *
 * Liest nur die von TileIndexBuilder geschriebene PHP-Datei. Mit OPcache ist
 * das ein Zugriff auf gemeinsamen Speicher: keine Verzeichnissuche, keine
 * Datenbank, keine Archivköpfe im Anfragepfad.
 */
final class TileIndex
{
    /** Höchste ausgelieferte Zoomstufe; darüber vergrößern die Clients selbst. */
    public const int MAX_ZOOM = 14;
    /** Zoomstufe des Suchrasters: jede Rasterzelle kennt die Gebiete, die sie berühren. */
    public const int GRID_ZOOM = 8;
    /** Passt auf keinen Slug ([a-z0-9-]+), kann also mit keinem Archiv kollidieren. */
    public const string FILE = '_index.php';
    /** Hochzählen, wenn sich der Aufbau der Indexdatei ändert: ein alter Index gilt dann als fehlend. */
    public const int FORMAT = 1;

    private const array EMPTY = ['base' => null, 'base_maxzoom' => -1, 'areas' => [], 'grid' => [], 'tilejson' => []];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public function __construct(
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Ein fehlender, fremder oder beschädigter Index heißt "keine Gebiete", nie ein Fehler.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        if (null === $this->data) {
            $this->data = self::EMPTY;
            $file = $this->dir . '/' . self::FILE;

            if (is_file($file)) {
                try {
                    $data = include $file;
                } catch (\Throwable $exception) {
                    // Abgeschnitten oder von Hand verändert: PHP meldet das als ParseError.
                    $data = $exception->getMessage();
                }

                if (\is_array($data) && self::FORMAT === ($data['format'] ?? null) && \is_array($data['areas'] ?? null) && \is_array($data['grid'] ?? null)) {
                    $this->data = $data + self::EMPTY;
                } else {
                    $this->logger?->error('Tile index {file} is not usable, run app:tiles:index: {reason}', ['file' => $file, 'reason' => \is_string($data) ? $data : 'unexpected format']);
                }
            }
        }

        return $this->data;
    }

    /**
     * Archive, die die Kachel enthalten können, in der Reihenfolge, in der sie
     * gefragt werden: bis zur größten Zoomstufe der Grundkarte nur diese, darüber
     * die Gebiete, deren Rechteck die Kachel berührt, neuester Stand zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $z, int $x, int $y): array
    {
        $data = $this->data();

        if ($z <= $data['base_maxzoom']) {
            return [$data['base']];
        }

        if ($z > self::MAX_ZOOM) {
            return [];
        }

        $areas = $data['areas'];

        if ($z >= self::GRID_ZOOM) {
            $shift = $z - self::GRID_ZOOM;
            $ids = $data['grid'][(($x >> $shift) << self::GRID_ZOOM) | ($y >> $shift)] ?? [];
        } else {
            // Zwischen Grundkarte und Raster (oder ganz ohne Grundkarte) bleibt nur, alle Gebiete zu prüfen.
            $ids = array_keys($areas);
        }

        // Die Kachelbereiche liegen für z14 im Index; kleinere Zoomstufen sind dieselben Zahlen, nach rechts geschoben.
        $shift = self::MAX_ZOOM - $z;
        $candidates = [];

        foreach ($ids as $id) {
            $area = $areas[$id];
            [$x0, $x1, $y0, $y1] = $area['range'];

            if ($z >= $area['minzoom'] && $z <= $area['maxzoom'] && $x >= $x0 >> $shift && $x <= $x1 >> $shift && $y >= $y0 >> $shift && $y <= $y1 >> $shift) {
                $candidates[] = $area;
            }
        }

        return $candidates;
    }

    public function archivePath(string $slug): string
    {
        return $this->dir . '/' . $slug . '.pmtiles';
    }

    /**
     * Nach einem Neuaufbau: nicht mit dem alten Stand weiterarbeiten.
     */
    public function reset(): void
    {
        $this->data = null;
    }
}
