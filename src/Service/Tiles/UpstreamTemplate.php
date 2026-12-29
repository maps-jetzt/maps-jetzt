<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Wohin Kacheln umgeleitet werden, die kein eigenes Archiv hat.
 *
 * OpenFreeMap trägt den Stand im Pfad (/planet/20261220_080001_pt/{z}/{x}/{y}.pbf)
 * und räumt alte Stände ab. Die aktuelle Vorlage holt app:tiles:upstream; im
 * Anfragepfad wird nur diese kleine Datei gelesen, nie das Netz gefragt. Eine
 * Vorlage, die länger als die TTL nicht erneuert wurde, gilt als unbekannt.
 *
 * Bewusst JSON und keine PHP-Datei: die Vorlage wird stündlich erneuert, und
 * eine PHP-Datei bliebe bei opcache.validate_timestamps=0 auf dem alten Stand.
 *
 * Mit APCu bleibt die gelesene Vorlage eine Minute im gemeinsamen Speicher:
 * Datei lesen und JSON dekodieren kosteten je Umleitung 19 von 215 µs. Länger
 * nicht, weil app:tiles:upstream auf der Kommandozeile läuft und den Speicher
 * der Web-Prozesse nicht leeren kann.
 */
final class UpstreamTemplate
{
    public const string FILE = '_upstream.json';
    private const int APCU_TTL = 60;

    public function __construct(
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
        #[Autowire('%tiles.upstream_ttl%')]
        private readonly int $ttl,
    ) {
    }

    public function tileUrl(int $z, int $x, int $y): ?string
    {
        if (\function_exists('apcu_enabled') && apcu_enabled()) {
            $stored = apcu_fetch($key = 'tiles-upstream:' . $this->dir, $cached);

            if (!$cached) {
                // Auch "keine Vorlage" merken, sonst liest jede Umleitung vergeblich die Datei.
                apcu_store($key, $stored = $this->read(), self::APCU_TTL);
            }
        } else {
            $stored = $this->read();
        }

        // Das Alter zählt bei jeder Anfrage, auch für eine Vorlage aus dem Speicher.
        if (null === $stored || $stored['fetched_at'] + $this->ttl < time()) {
            return null;
        }

        return strtr($stored['template'], ['{z}' => $z, '{x}' => $x, '{y}' => $y]);
    }

    /**
     * @return array{template: string, fetched_at: int}|null
     */
    public function read(): ?array
    {
        $json = @file_get_contents($this->dir . '/' . self::FILE);
        $stored = false === $json ? null : json_decode($json, true);

        return \is_array($stored) && \is_string($stored['template'] ?? null) && \is_int($stored['fetched_at'] ?? null) ? $stored : null;
    }

    public function store(string $template): void
    {
        // Nur https und alle drei Platzhalter: sonst leiten wir Besucher ins Leere oder auf fremde Schemata.
        if (!str_starts_with($template, 'https://') || !str_contains($template, '{z}') || !str_contains($template, '{x}') || !str_contains($template, '{y}')) {
            throw new \InvalidArgumentException('Not a usable tile URL template: ' . $template);
        }

        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }

        TileIndexBuilder::writeAtomically($this->dir . '/' . self::FILE, json_encode(['template' => $template, 'fetched_at' => time()], \JSON_UNESCAPED_SLASHES) . "\n");

        // Wirkt nur im eigenen Prozess (Tests, CLI mit apc.enable_cli); die Web-Prozesse warten die Minute ab.
        if (\function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_delete('tiles-upstream:' . $this->dir);
        }
    }
}
