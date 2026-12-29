<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Überträgt die Zeilen aus TileRequestLog in die Tabelle tile_request_count.
 *
 * Ablauf: Datei umbenennen (requests.<Kennung>.log), warten, bis niemand mehr
 * hineinschreibt, versiegeln, zusammenzählen, in einer Transaktion eintragen, löschen.
 *
 * Bricht das irgendwo ab, bleibt die umbenannte Datei liegen, und der nächste
 * Lauf nimmt sie zuerst. Ob sie schon eingetragen war, steht in den Zeilen
 * selbst: jede trägt die Kennung der zuletzt eingerechneten Datei, und dieselbe
 * Kennung ändert nichts mehr. Das genügt, weil eine neue Datei erst drankommt,
 * wenn die alte gelöscht ist – es gibt also höchstens eine liegengebliebene.
 */
final class TileRequestImporter
{
    private const string LINE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2}) (\d{1,2}) ([a-z0-9-]{1,255}|' . TileRequestLog::UPSTREAM . ')\n$/D';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%tiles.stats_dir%')]
        private readonly string $dir,
    ) {
    }

    /**
     * @return array{requests: int, skipped: int, full: bool}|null null: ein anderer Lauf ist noch dabei
     */
    public function flush(): ?array
    {
        $result = ['requests' => 0, 'skipped' => 0, 'full' => false];

        if (!is_dir($this->dir)) {
            return $result;
        }

        $lock = @fopen($this->dir . '/flush.lock', 'c');

        if (false === $lock) {
            throw new \RuntimeException('Cannot write to: ' . $this->dir);
        }

        if (!flock($lock, \LOCK_EX | \LOCK_NB)) {
            return null;
        }

        try {
            // Nicht glob(): das läse Klammern oder Sterne im Verzeichnisnamen als Muster.
            foreach (preg_grep('/^requests\.[0-9a-f]{16}\.log$/D', scandir($this->dir) ?: []) as $name) {
                $this->import($this->dir . '/' . $name, $result);
            }

            $active = $this->dir . '/' . TileRequestLog::FILE;

            if (is_file($active)) {
                $file = $this->dir . '/requests.' . bin2hex(random_bytes(8)) . '.log';

                if (!@rename($active, $file)) {
                    throw new \RuntimeException('Cannot rename: ' . $active);
                }

                $this->import($file, $result);
            }
        } finally {
            fclose($lock);
        }

        return $result;
    }

    /**
     * @param array{requests: int, skipped: int, full: bool} $result
     */
    private function import(string $file, array &$result): void
    {
        // Eine liegengebliebene Datei ist schon versiegelt und so nicht lesbar.
        @chmod($file, 0600);
        $handle = @fopen($file, 'r');

        // Wartet auf Anfragen, die gerade noch hineinschreiben. Nach dem Siegel ist der Inhalt endgültig.
        if (false === $handle || !flock($handle, \LOCK_EX) || !@chmod($file, TileRequestLog::SEALED_MODE)) {
            throw new \RuntimeException('Cannot read and seal (run as the user PHP-FPM runs as): ' . $file);
        }

        $counts = [];
        $requests = $skipped = 0;

        // Mit Grenze: nach einem Absturz kann die Datei lange Strecken ohne Zeilenende enthalten.
        while (false !== $line = fgets($handle, 512)) {
            // Ein unmögliches Datum würde die Datenbank ablehnen und damit jeden weiteren Lauf blockieren.
            if (1 === preg_match(self::LINE_PATTERN, $line, $match) && checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
                $key = "$match[1]-$match[2]-$match[3] $match[5] " . (int) $match[4];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                ++$requests;
            } else {
                ++$skipped;
            }
        }

        $full = ftell($handle) >= TileRequestLog::MAX_BYTES;
        fclose($handle);

        $batch = substr(basename($file, '.log'), \strlen('requests.'));

        $this->connection->transactional(static function (Connection $connection) use ($counts, $batch): void {
            foreach ($counts as $key => $count) {
                [$day, $area, $zoom] = explode(' ', $key);
                $connection->executeStatement(<<<'SQL'
                    INSERT INTO tile_request_count (day, area, zoom, requests, last_batch) VALUES (?, ?, ?, ?, ?)
                    ON CONFLICT (day, area, zoom) DO UPDATE
                    SET requests = tile_request_count.requests + excluded.requests, last_batch = excluded.last_batch
                    WHERE tile_request_count.last_batch <> excluded.last_batch
                    SQL, [$day, $area, $zoom, $count, $batch]);
            }
        });

        if (!@unlink($file)) {
            throw new \RuntimeException('Counted, but cannot delete: ' . $file);
        }

        $result['requests'] += $requests;
        $result['skipped'] += $skipped;
        $result['full'] = $result['full'] || $full;
    }
}
