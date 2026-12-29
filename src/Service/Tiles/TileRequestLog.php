<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Zählt Kachelanfragen: je Anfrage eine kurze Zeile ans Ende einer Datei,
 * "2026-12-29 14 hamburg". In die Datenbank überträgt sie TileRequestImporter.
 *
 * Mehr als Tag (UTC), Zoomstufe und Gebiet steht nicht darin – keine
 * IP-Adresse, kein User-Agent, keine Kachelkoordinaten.
 *
 * Zählen darf keine Kachel kosten: was sich nicht schreiben lässt, fehlt
 * in der Statistik und sonst nirgends.
 */
final class TileRequestLog
{
    public const string FILE = 'requests.log';
    /** Steht anstelle eines Gebiets, wenn kein Archiv die Kachel hatte. Passt auf keinen Slug ([a-z0-9-]+). */
    public const string UPSTREAM = '_upstream';
    /** Rund drei Millionen Anfragen. Läuft der Import nie, wächst die Datei bis hier und nicht weiter. */
    public const int MAX_BYTES = 64 * 1024 * 1024;
    /**
     * Dateirechte als Siegel: hier schreibt niemand mehr. Übersteht auch einen Absturz des Imports.
     * Erkannt wird es am fehlenden Leserecht des Besitzers. Das kommt sonst nicht vor, und ein übliches
     * "chmod -R 775 var" setzt es – ein Recht, das so ein Aufruf vergibt, sähe danach wie ein Siegel aus.
     */
    public const int SEALED_MODE = 0200;

    public function __construct(
        #[Autowire('%tiles.stats_dir%')]
        private readonly string $dir,
        private readonly int $maxBytes = self::MAX_BYTES,
    ) {
    }

    public function append(string $area, int $zoom): void
    {
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $handle = @fopen($this->dir . '/' . self::FILE, 'a');

            if (false === $handle) {
                if (!@mkdir($this->dir, 0775, true) && $attempt >= 2) {
                    return;
                }

                continue;
            }

            // Der Import benennt die Datei um, wartet auf alle, die sie noch gesperrt halten, und versiegelt sie.
            // Wer sie vorher geöffnet hat und die Sperre erst danach bekommt, muss die neue nehmen – sonst landete
            // die Zeile in einer Datei, die schon gelesen ist. Das Siegel hängt an der Datei selbst, weil der Pfad
            // nicht verlässlich ist: unter macOS führt er nach dem Umbenennen noch rund 0,1 ms zur alten Datei.
            if (@flock($handle, \LOCK_SH | \LOCK_NB)) {
                $stat = fstat($handle);

                if (0 !== ($stat['mode'] & 0400)) {
                    if ($stat['size'] < $this->maxBytes) {
                        @fwrite($handle, gmdate('Y-m-d') . " $zoom $area\n");
                    }

                    fclose($handle);

                    return;
                }
            }

            // Kommt nur im Augenblick des Umbenennens vor; insgesamt höchstens 5 ms, nach der Antwort.
            fclose($handle);
            usleep(250);
        }
    }
}
