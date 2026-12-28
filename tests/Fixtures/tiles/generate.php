<?php declare(strict_types=1);

/**
 * Erzeugt die Testarchive dieses Verzeichnisses neu:
 *
 *     php tests/Fixtures/tiles/generate.php [--verify=/pfad/zu/pmtiles]
 *
 * Geschrieben wird mit einem eigenen kleinen PMTiles-v3-Schreiber, damit die
 * Archive Blattverzeichnisse haben, ohne mehrere tausend Kacheln zu brauchen
 * (go-pmtiles legt Blätter erst an, wenn das Wurzelverzeichnis 16 KiB sprengt).
 * Mit --verify prüft die Referenzimplementierung go-pmtiles jedes Archiv
 * ("pmtiles verify") und liefert jede einzelne Kachel ("pmtiles tile"); beides
 * wird mit dem erwarteten Inhalt verglichen. Was und wie geprüft wurde, steht in
 * README.md nebenan.
 */

use App\Service\Tiles\PmtilesReader;
use App\Tests\Tiles\TileFixtures;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$verify = null;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--verify=')) {
        $verify = substr($argument, 9);
    }
}

function varint(int $value): string
{
    $bytes = '';

    while ($value >= 0x80) {
        $bytes .= chr(($value & 0x7F) | 0x80);
        $value >>= 7;
    }

    return $bytes . chr($value);
}

/**
 * @param list<array{0: int, 1: int, 2: int, 3: int}> $entries ID, Lauflänge, Länge, Offset
 */
function directory(array $entries): string
{
    $bytes = varint(count($entries));
    $last = 0;

    foreach ($entries as [$id]) {
        $bytes .= varint($id - $last);
        $last = $id;
    }

    foreach ([1, 2] as $column) {
        foreach ($entries as $entry) {
            $bytes .= varint($entry[$column]);
        }
    }

    $next = null;

    foreach ($entries as [, , $length, $offset]) {
        $bytes .= varint($offset === $next ? 0 : $offset + 1);
        $next = $offset + $length;
    }

    return gzencode($bytes, 9);
}

foreach (TileFixtures::ARCHIVES as $slug => $archive) {
    $tiles = [];

    foreach (TileFixtures::tiles($slug) as [$z, $x, $y]) {
        $tiles[PmtilesReader::zxyToTileId($z, $x, $y)] = gzencode(TileFixtures::body($slug, $z, $x, $y), 9);
    }

    ksort($tiles);

    // Kacheldaten: gleicher Inhalt liegt nur einmal im Archiv, direkt
    // aufeinanderfolgende IDs mit gleichem Inhalt werden zu einem Lauf.
    $data = '';
    $offsets = [];
    $entries = [];

    foreach ($tiles as $id => $bytes) {
        $offsets[$bytes] ??= [strlen($data), $data .= $bytes][0];
        $last = array_key_last($entries);

        if (null !== $last && $entries[$last][3] === $offsets[$bytes] && $entries[$last][0] + $entries[$last][1] === $id) {
            ++$entries[$last][1];
        } else {
            $entries[] = [$id, 1, strlen($bytes), $offsets[$bytes]];
        }
    }

    $leaves = '';
    $root = $entries;

    if ($archive['leaf_size'] > 0) {
        $root = [];

        foreach (array_chunk($entries, $archive['leaf_size']) as $chunk) {
            $leaf = directory($chunk);
            $root[] = [$chunk[0][0], 0, strlen($leaf), strlen($leaves)];
            $leaves .= $leaf;
        }
    }

    $rootBytes = directory($root);
    $metadata = gzencode(json_encode([
        'name' => $archive['name'],
        'attribution' => '<a href="https://www.openstreetmap.org/copyright">&copy; OpenStreetMap contributors</a>',
        'osm_date' => '2026-12-' . substr($archive['version'], 6, 2),
        'vector_layers' => [['id' => 'water', 'fields' => (object) [], 'minzoom' => 0, 'maxzoom' => 14]],
    ], JSON_UNESCAPED_SLASHES), 9);

    [$minLon, $minLat, $maxLon, $maxLat] = $archive['bbox'];
    $degrees = static fn (float $value): int => (int) round($value * 10000000);
    $rootOffset = 127;
    $metadataOffset = $rootOffset + strlen($rootBytes);
    $leafOffset = $metadataOffset + strlen($metadata);
    $dataOffset = $leafOffset + strlen($leaves);

    $header = "PMTiles\x03"
        . pack('P11', $rootOffset, strlen($rootBytes), $metadataOffset, strlen($metadata), $leafOffset, strlen($leaves), $dataOffset, strlen($data), count($tiles), count($entries), count($offsets))
        // geclustert, Verzeichnisse gzip, Kacheln gzip, Typ MVT
        . pack('C6', 1, PmtilesReader::COMPRESSION_GZIP, PmtilesReader::COMPRESSION_GZIP, PmtilesReader::TILE_TYPE_MVT, $archive['minzoom'], $archive['maxzoom'])
        . pack('l4', $degrees($minLon), $degrees($minLat), $degrees($maxLon), $degrees($maxLat))
        . pack('Cl2', $archive['minzoom'], $degrees(($minLon + $maxLon) / 2), $degrees(($minLat + $maxLat) / 2));

    $file = __DIR__ . "/$slug.pmtiles";
    file_put_contents($file, $header . $rootBytes . $metadata . $leaves . $data);
    file_put_contents(__DIR__ . "/$slug.json", json_encode([
        'slug' => $slug,
        'name' => $archive['name'],
        'kind' => $archive['kind'],
        'bbox' => $archive['bbox'],
        'minzoom' => $archive['minzoom'],
        'maxzoom' => $archive['maxzoom'],
        'source' => "https://btrfs.openfreemap.com/areas/planet/{$archive['version']}/tiles.pmtiles",
        'source_version' => $archive['version'],
        'osm_date' => '2026-12-' . substr($archive['version'], 6, 2),
        'extracted_at' => '2026-12-28T12:00:00+00:00',
        'region' => $archive['region'],
        'criticalmass' => 'city' === $slug ? ['id' => 1, 'slug' => 'hamburg'] : null,
        'file_size' => filesize($file),
        'tile_count' => count($tiles),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

    $runs = count(array_filter($entries, static fn (array $entry): bool => $entry[1] > 1));
    printf(
        "%-6s %6d Bytes, %4d Kacheln, %3d Einträge (%d mit run_length > 1, längster Lauf %d), %d Inhalte, %d Blätter\n",
        $slug, filesize($file), count($tiles), count($entries), $runs, max(array_column($entries, 1)), count($offsets), $archive['leaf_size'] > 0 ? count($root) : 0,
    );

    if (null === $verify) {
        continue;
    }

    passthru(escapeshellarg($verify) . ' verify ' . escapeshellarg($file) . ' 2>&1', $exit);
    $checked = 0;
    $candidates = TileFixtures::tiles($slug);

    // Die Löcher und ein Rand um das Gebiet müssen leer sein.
    foreach ($archive['holes'] as $hole) {
        $candidates[] = $hole;
    }

    foreach ($candidates as [$z, $x, $y]) {
        $stored = (string) shell_exec(escapeshellarg($verify) . ' tile ' . escapeshellarg($file) . " $z $x $y 2>/dev/null");
        $expected = in_array([$z, $x, $y], $archive['holes'], true) ? '' : $tiles[PmtilesReader::zxyToTileId($z, $x, $y)];

        if ($stored !== $expected || ('' !== $stored && gzdecode($stored) !== TileFixtures::body($slug, $z, $x, $y))) {
            $exit = 1;
            echo "  ABWEICHUNG bei $z/$x/$y\n";
        }

        ++$checked;
    }

    echo "  go-pmtiles: verify " . (0 === $exit ? 'ok' : 'FEHLER') . ", $checked Kacheln byteweise verglichen\n";

    if (0 !== $exit) {
        exit(1);
    }
}
