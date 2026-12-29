<?php declare(strict_types=1);

namespace App\Tests\Tiles;

/**
 * Beschreibt die drei eingecheckten Testarchive unter tests/Fixtures/tiles.
 * Der Generator (generate.php) und die Tests rechnen Inhalt und Lage jeder
 * Kachel aus derselben Beschreibung, es gibt also keine zweite Wahrheit.
 */
final class TileFixtures
{
    public const string DIR = __DIR__ . '/../Fixtures/tiles';

    /**
     * world:  Grundkarte z0-5, außerhalb Europas überall dieselbe Kachel -> lange Läufe (run_length > 1).
     * region: z0-14 mit Blattverzeichnissen (64 Einträge je Blatt), älterer Stand, z12 einheitlich,
     *         per Bounding-Box ausgeschnitten, zwei Kacheln fehlen trotzdem (innen -> 204, am Rand -> Umleitung).
     * city:   liegt in region, neuerer Stand, per Polygon ausgeschnitten: fehlende Kacheln
     *         müssen aus region kommen.
     */
    public const array ARCHIVES = [
        'world' => [
            'name' => 'Welt', 'kind' => 'base', 'bbox' => [-180.0, -85.0511287, 180.0, 85.0511287],
            'minzoom' => 0, 'maxzoom' => 5, 'version' => '20261220_080001_pt', 'region' => false,
            'leaf_size' => 0, 'holes' => [],
        ],
        'region' => [
            'name' => 'Region', 'kind' => 'area', 'bbox' => [9.8, 53.4, 10.2, 53.6],
            'minzoom' => 0, 'maxzoom' => 14, 'version' => '20261220_080001_pt', 'region' => false,
            'leaf_size' => 64, 'holes' => [self::TILE_REGION_HOLE, self::TILE_REGION_EDGE_HOLE],
        ],
        'city' => [
            'name' => 'Stadt', 'kind' => 'area', 'bbox' => [9.95, 53.5, 10.05, 53.56],
            'minzoom' => 0, 'maxzoom' => 14, 'version' => '20261227_080001_pt', 'region' => true,
            'leaf_size' => 0, 'holes' => [self::TILE_CITY_HOLE, [13, 4323, 2647]],
        ],
    ];

    /** In beiden Archiven vorhanden; city ist neuer und gewinnt. */
    public const array TILE_IN_BOTH = [14, 8647, 5294];
    /** Nur in region. */
    public const array TILE_REGION_ONLY = [14, 8640, 5297];
    /** Fehlt in city (Polygon-Ausschnitt), region hat sie. */
    public const array TILE_CITY_HOLE = [14, 8646, 5294];
    /** Liegt nur im Rechteck von region und fehlt dort. */
    public const array TILE_REGION_HOLE = [14, 8652, 5303];
    /** Fehlt ebenfalls in region, liegt aber in der äußersten Spalte des Rechtecks. */
    public const array TILE_REGION_EDGE_HOLE = [14, 8638, 5300];
    /** Weit weg von allen Gebieten. */
    public const array TILE_OUTSIDE = [14, 8800, 5373];

    /** @var array<string, array{0: string|null, 1: string|null}> */
    private static array $savedEnv = [];

    /**
     * Unkomprimierter Inhalt einer Kachel: lesbarer Kopf plus Füllung, damit die
     * Längen im Verzeichnis auch Zwei-Byte-Varints brauchen.
     */
    public static function body(string $slug, int $z, int $x, int $y): string
    {
        $label = match (true) {
            'world' === $slug && !self::covers([-30.0, 30.0, 60.0, 75.0], $z, $x, $y) => 'world:ocean',
            'region' === $slug && 12 === $z => 'region:flat',
            default => "$slug:$z/$x/$y",
        };

        return $label . "\n" . hash_hkdf('sha256', $label, 1 + crc32($label) % 150);
    }

    /**
     * @return list<array{0: int, 1: int, 2: int}> alle Kacheln eines Archivs
     */
    public static function tiles(string $slug): array
    {
        $archive = self::ARCHIVES[$slug];
        $tiles = [];

        for ($z = $archive['minzoom']; $z <= $archive['maxzoom']; ++$z) {
            [$x0, $x1, $y0, $y1] = self::range($archive['bbox'], $z);

            for ($x = $x0; $x <= $x1; ++$x) {
                for ($y = $y0; $y <= $y1; ++$y) {
                    if (!\in_array([$z, $x, $y], $archive['holes'], true)) {
                        $tiles[] = [$z, $x, $y];
                    }
                }
            }
        }

        return $tiles;
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $bbox
     *
     * @return array{0: int, 1: int, 2: int, 3: int} x0, x1, y0, y1
     */
    public static function range(array $bbox, int $z): array
    {
        $max = (1 << $z) - 1;
        $x = static fn (float $lon): int => max(0, min($max, (int) floor(($lon + 180) / 360 * (1 << $z))));
        $y = static fn (float $lat): int => max(0, min($max, (int) floor((1 - asinh(tan(deg2rad($lat))) / M_PI) / 2 * (1 << $z))));

        return [$x($bbox[0]), $x($bbox[2]), $y($bbox[3]), $y($bbox[1])];
    }

    /**
     * Kopiert Archive und Begleitdateien in ein frisches Verzeichnis.
     *
     * @param list<string> $slugs
     */
    public static function copyTo(string $dir, array $slugs = ['world', 'region', 'city']): void
    {
        foreach ($slugs as $slug) {
            copy(self::DIR . "/$slug.pmtiles", "$dir/$slug.pmtiles");
            copy(self::DIR . "/$slug.json", "$dir/$slug.json");
        }
    }

    /**
     * Umgebungsvariablen für den Testkernel, bis restoreEnv(). In $_ENV und $_SERVER: Symfony
     * fragt $_ENV zuerst, und dort steht, was .env oder die echte Umgebung vorgeben. Ein dort
     * eingetragenes TILES_DIR oder TILES_HOST darf die Tests weder umlenken noch ihr Ziel werden.
     *
     * @param array<string, string> $values
     */
    public static function setEnv(array $values): void
    {
        foreach ($values as $name => $value) {
            self::$savedEnv[$name] ??= [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    public static function restoreEnv(): void
    {
        foreach (self::$savedEnv as $name => [$env, $server]) {
            if (null === $env) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }

            if (null === $server) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
        }

        self::$savedEnv = [];
    }

    public static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/maps-jetzt-tiles-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}[!.]*', \GLOB_BRACE) ?: [] as $entry) {
            is_dir($entry) ? self::removeDir($entry) : unlink($entry);
        }

        @rmdir($dir);
    }

    private static function covers(array $bbox, int $z, int $x, int $y): bool
    {
        [$x0, $x1, $y0, $y1] = self::range($bbox, $z);

        return $x >= $x0 && $x <= $x1 && $y >= $y0 && $y <= $y1;
    }
}
