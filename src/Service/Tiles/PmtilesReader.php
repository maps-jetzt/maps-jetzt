<?php declare(strict_types=1);

namespace App\Service\Tiles;

/**
 * Liest Kacheln aus einem PMTiles-v3-Archiv – reines PHP, braucht nur ext-zlib.
 *
 * Pro Anfrage entsteht ein neuer Reader. Ohne APCu heißt das: Datei öffnen, die
 * ersten 16 KiB lesen (Kopf und Wurzelverzeichnis), entpacken, dekodieren, bei
 * großen Archiven dasselbe für ein Blattverzeichnis – gemessen 0,13 ms (Stadt)
 * bis 0,47 ms (Deutschland). Mit APCu liegen die dekodierten Verzeichnisse im
 * gemeinsamen Speicher und es bleibt ein fseek/fread für die Kachel (0,04 ms).
 *
 * Ein Verzeichnis sind vier Spalten (Kachel-IDs, Lauflängen, Längen, Offsets),
 * entweder als PHP-Listen (frisch dekodiert) oder als vier Binärstrings mit
 * fester Breite (für APCu). Ganzzahl-Listen aus APCu zu holen kostet so viel wie
 * neu zu dekodieren, Strings sind dort nur ein memcpy.
 *
 * Alle Fehler kommen als \RuntimeException: ein beschädigtes Archiv darf beim
 * Ausliefern übersprungen werden.
 */
final class PmtilesReader
{
    public const int COMPRESSION_NONE = 1;
    public const int COMPRESSION_GZIP = 2;
    public const int TILE_TYPE_MVT = 1;

    private const int HEADER_SIZE = 127;
    /** Laut Spezifikation passen Kopf und Wurzelverzeichnis in die ersten 16 KiB. */
    private const int FIRST_READ = 16384;
    private const int MAX_DEPTH = 4;
    /** Einträge ersetzter Archive (anderer Schlüssel) sollen nicht ewig liegen bleiben. */
    private const int APCU_TTL = 86400;

    /** @var resource|null */
    private $handle = null;
    /** @var array<string, int|float>|null */
    private ?array $header = null;
    /** @var array{0: list<int>|string, 1: list<int>|string, 2: list<int>|string, 3: list<int>|string}|null */
    private ?array $root = null;
    private ?string $cacheKey = null;
    /** Inode, Änderungszeit und Größe der Datei, zu der die Verzeichnisse aus APCu gehören. */
    private ?string $identity = null;
    private int $size = 0;

    public function __construct(private readonly string $path, bool $useApcu = true)
    {
        if ($useApcu && \function_exists('apcu_enabled') && apcu_enabled() && false !== $stat = @stat($path)) {
            // Im Schlüssel: ein ersetztes Archiv bekommt nie alte Verzeichnisse. Die Inode gehört dazu,
            // weil Änderungszeit (in Sekunden) und Größe zweier Archive gleich sein können.
            $this->identity = $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size'];
            $this->cacheKey = 'pmtiles:' . $path . ':' . $this->identity;
        }
    }

    public function __destruct()
    {
        if (null !== $this->handle) {
            fclose($this->handle);
        }
    }

    /**
     * @return array<string, int|float>
     */
    public function header(): array
    {
        if (null === $this->header) {
            $this->loadHeaderAndRoot();
        }

        return $this->header;
    }

    /**
     * Absoluter Offset und Länge der Kachel in der Datei, null wenn sie fehlt.
     * Getrennt vom Lesen, damit ein 304 ohne Zugriff auf die Kacheldaten auskommt.
     *
     * @return array{0: int, 1: int}|null
     */
    public function findTile(int $z, int $x, int $y): ?array
    {
        if ($z < 0 || $z > 26 || $x < 0 || $y < 0 || $x >= (1 << $z) || $y >= (1 << $z)) {
            return null;
        }

        $header = $this->header();

        if ($z < $header['minZoom'] || $z > $header['maxZoom']) {
            return null;
        }

        $tileId = self::zxyToTileId($z, $x, $y);
        $directory = $this->root;

        for ($depth = 0; $depth < self::MAX_DEPTH; ++$depth) {
            $entry = self::searchDirectory($directory, $tileId);

            if (null === $entry) {
                return null;
            }

            [$entryId, $runLength, $length, $offset] = $entry;

            // Nur bei frisch dekodierten Listen möglich: Offset + Länge des Vorgängers über 2^63.
            if (!\is_int($offset)) {
                throw new \RuntimeException('PMTiles: corrupt directory (offset out of range): ' . $this->path);
            }

            if (0 === $runLength) {
                $directory = $this->loadLeaf($header['leafDirectoryOffset'] + $offset, $length);
                continue;
            }

            return $tileId - $entryId < $runLength && $length > 0 ? [$header['tileDataOffset'] + $offset, $length] : null;
        }

        throw new \RuntimeException('PMTiles: directories nested too deeply: ' . $this->path);
    }

    /**
     * Kachel so, wie sie im Archiv liegt (siehe header()['tileCompression']).
     */
    public function getTile(int $z, int $x, int $y): ?string
    {
        $location = $this->findTile($z, $x, $y);

        return null === $location ? null : $this->read($location[0], $location[1]);
    }

    public function read(int $offset, int $length): string
    {
        $handle = $this->open();

        // Vor dem Lesen prüfen: fread legt den Puffer in voller Länge an, und eine kaputte
        // Längenangabe (der Kopf hat keine Prüfsumme) wäre sonst ein nicht abfangbarer Speicherfehler.
        $data = $offset >= 0 && $length > 0 && $offset + $length <= $this->size && 0 === fseek($handle, $offset) ? fread($handle, $length) : '';

        // Lokale Dateien liefern in einem fread alles; weniger heißt: Datei zu kurz.
        if (false === $data || \strlen($data) !== $length) {
            throw new \RuntimeException(\sprintf('PMTiles: cannot read %d bytes at offset %d: %s', $length, $offset, $this->path));
        }

        return $data;
    }

    /**
     * JSON-Metadaten des Archivs (Namensnennung, vector_layers, osm_date ...).
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        $header = $this->header();

        if (0 === $header['metadataLength']) {
            return [];
        }

        $metadata = json_decode($this->decompress($this->read($header['metadataOffset'], $header['metadataLength'])), true);

        return \is_array($metadata) ? $metadata : [];
    }

    /**
     * Läuft durch alle Verzeichnisse und prüft sie gegen Kopf und Dateigröße.
     * Fängt abgebrochene Downloads ab, bevor ein Archiv in Betrieb geht.
     *
     * @return int Anzahl adressierter Kacheln
     */
    public function verify(): int
    {
        $header = $this->header();
        $this->assertComplete();
        $tiles = 0;
        $pending = [[$this->readDirectory($header['rootDirectoryOffset'], $header['rootDirectoryLength']), 1]];

        while ([] !== $pending) {
            [[$ids, $runLengths, $lengths, $offsets], $depth] = array_pop($pending);

            foreach ($ids as $i => $id) {
                if ($runLengths[$i] > 0) {
                    if ($offsets[$i] + $lengths[$i] > $header['tileDataLength']) {
                        throw new \RuntimeException('PMTiles: entry points beyond the tile data: ' . $this->path);
                    }

                    $tiles += $runLengths[$i];
                } elseif ($depth >= self::MAX_DEPTH) {
                    throw new \RuntimeException('PMTiles: directories nested too deeply: ' . $this->path);
                } elseif ($offsets[$i] + $lengths[$i] > $header['leafDirectoryLength']) {
                    throw new \RuntimeException('PMTiles: entry points beyond the leaf directories: ' . $this->path);
                } else {
                    $pending[] = [$this->readDirectory($header['leafDirectoryOffset'] + $offsets[$i], $lengths[$i]), $depth + 1];
                }
            }
        }

        // 0 im Kopf heißt "unbekannt".
        if (0 === $tiles || ($header['addressedTiles'] > 0 && $header['addressedTiles'] !== $tiles)) {
            throw new \RuntimeException(\sprintf('PMTiles: %d tiles in the directories, %d according to the header: %s', $tiles, $header['addressedTiles'], $this->path));
        }

        return $tiles;
    }

    /**
     * Billige Vorprüfung ohne Gang durch die Verzeichnisse: reicht die Datei so
     * weit, wie ihr Kopf sagt? Fängt abgeschnittene Archive ab.
     */
    public function assertComplete(): void
    {
        $header = $this->header();
        $this->open();

        foreach (['rootDirectory', 'metadata', 'leafDirectory', 'tileData'] as $section) {
            $offset = $header[$section . 'Offset'];
            $length = $header[$section . 'Length'];

            if ($offset < 0 || $length < 0 || $offset + $length > $this->size) {
                throw new \RuntimeException('PMTiles: file is shorter than its header says: ' . $this->path);
            }
        }
    }

    /**
     * Hilbert-Kachel-ID nach PMTiles v3.
     */
    public static function zxyToTileId(int $z, int $x, int $y): int
    {
        // Kacheln aller kleineren Zoomstufen: (4^z - 1) / 3.
        $id = intdiv((1 << ($z * 2)) - 1, 3);

        for ($a = $z - 1; $a >= 0; --$a) {
            $s = 1 << $a;
            $rx = $x & $s;
            $ry = $y & $s;
            $id += ((3 * $rx) ^ $ry) << $a;

            if (0 === $ry) {
                if (0 !== $rx) {
                    $x = $s - 1 - $x;
                    $y = $s - 1 - $y;
                }

                [$x, $y] = [$y, $x];
            }

            // Ab hier zählen nur noch die Bits unterhalb von $s.
            $x &= $s - 1;
            $y &= $s - 1;
        }

        return $id;
    }

    /**
     * Letzter Eintrag, dessen Kachel-ID <= $tileId ist: [ID, Lauflänge, Länge, Offset].
     *
     * @param array{0: list<int>|string, 1: list<int>|string, 2: list<int>|string, 3: list<int>|string} $directory
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    public static function searchDirectory(array $directory, int $tileId): ?array
    {
        [$ids, $runLengths, $lengths, $offsets] = $directory;
        $packed = \is_string($ids);
        $low = 0;
        $high = ($packed ? \strlen($ids) >> 3 : \count($ids)) - 1;
        $found = -1;
        $foundId = 0;

        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            $id = $packed ? unpack('P', $ids, $middle << 3)[1] : $ids[$middle];

            if ($id <= $tileId) {
                $found = $middle;
                $foundId = $id;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        if ($found < 0) {
            return null;
        }

        return $packed
            ? [$foundId, unpack('V', $runLengths, $found << 2)[1], unpack('V', $lengths, $found << 2)[1], unpack('P', $offsets, $found << 3)[1]]
            : [$foundId, $runLengths[$found], $lengths[$found], $offsets[$found]];
    }

    /**
     * Spaltenweise Varints: Anzahl, ID-Differenzen, Lauflängen, Längen, Offsets.
     *
     * Bewusst vier ausgeschriebene Schleifen: das Dekodieren ist ohne APCu der
     * teuerste Schritt einer Anfrage, und die kompakteren Fassungen mit einer
     * gemeinsamen Schleife waren gemessen 20 bis 35 % langsamer (4096 Einträge:
     * 0,37 ms gegen 0,45 bis 0,50 ms).
     *
     * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>}
     */
    public static function decodeDirectory(string $bytes): array
    {
        $size = \strlen($bytes);
        // Polster: ein abgeschnittener Varint beendet die Schleifen, statt über das Ende zu lesen.
        $bytes .= "\0\0\0\0\0\0\0\0\0\0";
        $p = 0;
        $count = 0;
        $shift = 0;

        do {
            $byte = \ord($bytes[$p++]);
            $count |= ($byte & 0x7F) << $shift;
            $shift += 7;
        } while ($byte >= 0x80 && $shift < 63);

        // Jeder Eintrag belegt mindestens ein Byte je Spalte.
        if ($count < 0 || $count * 4 > $size) {
            throw new \RuntimeException('PMTiles: corrupt directory (entry count)');
        }

        // Hinter dem Ende liest jeder Eintrag genau ein Nullbyte; mit so viel Polster laufen kaputte
        // Daten ohne Prüfung je Byte bis zum Längenvergleich am Schluss durch.
        $bytes .= str_repeat("\0", $count * 4);

        $ids = [];
        $last = 0;

        for ($i = 0; $i < $count; ++$i) {
            $byte = \ord($bytes[$p++]);

            if ($byte < 0x80) {
                $last += $byte;
            } else {
                $value = $byte & 0x7F;
                $shift = 7;

                do {
                    $byte = \ord($bytes[$p++]);
                    $value |= ($byte & 0x7F) << $shift;
                    $shift += 7;
                } while ($byte >= 0x80 && $shift < 63);

                $last += $value;
            }

            // IDs sind Differenzen zum Vorgänger.
            $ids[] = $last;
        }

        // Eine Summe über 2^63 wird in PHP zu float – so groß ist keine Kachel-ID.
        if (!\is_int($last)) {
            throw new \RuntimeException('PMTiles: corrupt directory (tile id out of range)');
        }

        $runLengths = [];

        for ($i = 0; $i < $count; ++$i) {
            $byte = \ord($bytes[$p++]);

            if ($byte < 0x80) {
                $runLengths[] = $byte;
            } else {
                $value = $byte & 0x7F;
                $shift = 7;

                do {
                    $byte = \ord($bytes[$p++]);
                    $value |= ($byte & 0x7F) << $shift;
                    $shift += 7;
                } while ($byte >= 0x80 && $shift < 63);

                $runLengths[] = $value;
            }
        }

        $lengths = [];

        for ($i = 0; $i < $count; ++$i) {
            $byte = \ord($bytes[$p++]);

            if ($byte < 0x80) {
                $lengths[] = $byte;
            } else {
                $value = $byte & 0x7F;
                $shift = 7;

                do {
                    $byte = \ord($bytes[$p++]);
                    $value |= ($byte & 0x7F) << $shift;
                    $shift += 7;
                } while ($byte >= 0x80 && $shift < 63);

                $lengths[] = $value;
            }
        }

        $offsets = [];
        $next = 0;

        for ($i = 0; $i < $count; ++$i) {
            $value = \ord($bytes[$p++]);

            if ($value >= 0x80) {
                $value &= 0x7F;
                $shift = 7;

                do {
                    $byte = \ord($bytes[$p++]);
                    $value |= ($byte & 0x7F) << $shift;
                    $shift += 7;
                } while ($byte >= 0x80 && $shift < 63);
            }

            // 0 heißt "direkt hinter dem Vorgänger" (außer beim ersten Eintrag), sonst Offset + 1.
            $offset = (0 === $value && $i > 0) ? $next : $value - 1;
            $offsets[] = $offset;
            $next = $offset + $lengths[$i];
        }

        if ($p !== $size) {
            throw new \RuntimeException('PMTiles: corrupt directory (length mismatch)');
        }

        return [$ids, $runLengths, $lengths, $offsets];
    }

    /**
     * Feste Breite für APCu: IDs und Offsets als uint64 LE, Lauflängen und Längen als uint32 LE.
     *
     * @param array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>} $directory
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    public static function packDirectory(array $directory): array
    {
        if ([] === $directory[0]) {
            return ['', '', '', ''];
        }

        // Lauflängen und Längen sind laut Spezifikation uint32, größere würde pack() stillschweigend
        // abschneiden; ein Offset über 2^63 ist beim Dekodieren zu float geworden. Die Prüfung steht
        // hier und nicht in decodeDirectory(): dort machte sie das Dekodieren, also jede Anfrage ohne
        // APCu, gemessen 12 % langsamer (4096 Einträge: 0,42 statt 0,37 ms).
        if (max($directory[1]) > 0xFFFFFFFF || max($directory[2]) > 0xFFFFFFFF || !\is_int(max($directory[3]))) {
            throw new \RuntimeException('PMTiles: corrupt directory (value out of range)');
        }

        return [pack('P*', ...$directory[0]), pack('V*', ...$directory[1]), pack('V*', ...$directory[2]), pack('P*', ...$directory[3])];
    }

    private function loadHeaderAndRoot(): void
    {
        if (null !== $this->cacheKey && \is_array($cached = apcu_fetch($this->cacheKey))) {
            [$this->header, $this->root] = $cached;

            return;
        }

        $handle = $this->open();
        rewind($handle);
        $first = (string) fread($handle, self::FIRST_READ);

        if (\strlen($first) < self::HEADER_SIZE || !str_starts_with($first, "PMTiles\x03")) {
            throw new \RuntimeException('PMTiles: not a PMTiles v3 archive: ' . $this->path);
        }

        $header = unpack(
            'ProotDirectoryOffset/ProotDirectoryLength/PmetadataOffset/PmetadataLength'
            . '/PleafDirectoryOffset/PleafDirectoryLength/PtileDataOffset/PtileDataLength'
            . '/PaddressedTiles/PtileEntries/PtileContents'
            . '/Cclustered/CinternalCompression/CtileCompression/CtileType/CminZoom/CmaxZoom'
            . '/VminLon/VminLat/VmaxLon/VmaxLat',
            $first,
            8,
        );

        foreach (['minLon', 'minLat', 'maxLon', 'maxLat'] as $key) {
            // Vorzeichenbehaftete 32-Bit-Zahl in Zehnmillionstel Grad.
            $header[$key] = ($header[$key] >= 0x80000000 ? $header[$key] - 0x100000000 : $header[$key]) / 1e7;
        }

        $this->header = $header;
        $offset = $header['rootDirectoryOffset'];
        $length = $header['rootDirectoryLength'];
        $this->root = self::decodeDirectory($this->decompress(
            $offset >= 0 && $length >= 0 && $offset + $length <= \strlen($first) ? substr($first, $offset, $length) : $this->read($offset, $length),
        ));

        if (null !== $this->cacheKey) {
            $this->root = self::packDirectory($this->root);
            apcu_store($this->cacheKey, [$this->header, $this->root], self::APCU_TTL);
        }
    }

    /**
     * @return resource
     */
    private function open()
    {
        if (null === $this->handle) {
            $handle = @fopen($this->path, 'rb');

            if (false === $handle) {
                throw new \RuntimeException('PMTiles: cannot open archive: ' . $this->path);
            }

            $stat = fstat($handle);

            // Der Konstruktor hat den Pfad gesehen, geöffnet wird erst jetzt. Hat app:tiles:extract
            // das Archiv dazwischen ersetzt, gehören die Verzeichnisse aus APCu zur alten Datei und
            // ihre Offsets zeigen in der neuen auf fremde Bytes: lieber abbrechen als die ausliefern.
            if (null !== $this->identity && $this->identity !== $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size']) {
                fclose($handle);

                throw new \RuntimeException('PMTiles: archive was replaced during the request: ' . $this->path);
            }

            $this->handle = $handle;
            $this->size = $stat['size'];
        }

        return $this->handle;
    }

    /**
     * @return array{0: list<int>|string, 1: list<int>|string, 2: list<int>|string, 3: list<int>|string}
     */
    private function loadLeaf(int $offset, int $length): array
    {
        if (null === $this->cacheKey) {
            return $this->readDirectory($offset, $length);
        }

        $key = $this->cacheKey . ':' . $offset;

        if (!\is_array($leaf = apcu_fetch($key))) {
            $leaf = self::packDirectory($this->readDirectory($offset, $length));
            apcu_store($key, $leaf, self::APCU_TTL);
        }

        return $leaf;
    }

    /**
     * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>}
     */
    private function readDirectory(int $offset, int $length): array
    {
        return self::decodeDirectory($this->decompress($this->read($offset, $length)));
    }

    private function decompress(string $bytes): string
    {
        $compression = $this->header['internalCompression'];

        if (self::COMPRESSION_NONE === $compression) {
            return $bytes;
        }

        if (self::COMPRESSION_GZIP !== $compression || false === $plain = @gzdecode($bytes)) {
            throw new \RuntimeException('PMTiles: cannot decompress directory: ' . $this->path);
        }

        return $plain;
    }
}
