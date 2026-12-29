<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Findet das neueste Planet-Archiv von OpenFreeMap und merkt sich den Stand für
 * den Adminbereich: der fragt nie selbst im Netz nach.
 *
 * OpenFreeMap legt jeden Stand unter areas/planet/<Stand>/ ab und führt alle
 * Dateien in files.txt. Der Stand (z. B. 20261227_080001_pt) sortiert als Text
 * zeitlich, der größte ist der neueste.
 */
final class PlanetLocator
{
    public const string FILE = '_planet.json';
    private const string VERSION = '\d{8}_\d{6}_pt';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%tiles.planet_index%')]
        private readonly string $indexUrl,
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function latest(): string
    {
        return $this->url($this->versions()[0]);
    }

    public function url(string $version): string
    {
        if (1 !== preg_match('/^' . self::VERSION . '$/D', $version)) {
            throw new \InvalidArgumentException('Not a planet version: ' . $version);
        }

        return substr($this->indexUrl, 0, (int) strrpos($this->indexUrl, '/')) . '/areas/planet/' . $version . '/tiles.pmtiles';
    }

    /**
     * @return non-empty-list<string> alle Stände, die es gerade gibt, der neueste zuerst
     */
    public function versions(): array
    {
        $index = $this->httpClient->request('GET', $this->indexUrl, [
            'headers' => ['User-Agent' => 'maps.jetzt tile mirror (+https://maps.jetzt/)'],
            'timeout' => 20,
            'max_duration' => 120,
        ])->getContent();

        if (0 === preg_match_all('#areas/planet/(' . self::VERSION . ')/tiles\.pmtiles#', $index, $matches)) {
            throw new PlanetListUnusable('No planet archive listed in ' . $this->indexUrl);
        }

        $versions = array_values(array_unique($matches[1]));
        rsort($versions);

        try {
            TileIndexBuilder::writeAtomically($this->dir . '/' . self::FILE, json_encode(['version' => $versions[0], 'checked_at' => time()]) . "\n");
        } catch (\RuntimeException $exception) {
            // Die Auskunft selbst stimmt trotzdem; nur der Adminbereich zeigt weiter den alten Stand.
            $this->logger?->error('Newest planet version not remembered: {message}', ['message' => $exception->getMessage()]);
        }

        return $versions;
    }

    /**
     * Ergebnis der letzten erfolgreichen Suche, ohne Netzzugriff.
     *
     * @return array{version: string, checked_at: int}|null
     */
    public function lastKnown(): ?array
    {
        $json = @file_get_contents($this->dir . '/' . self::FILE);
        $stored = false === $json ? null : json_decode($json, true);

        return \is_array($stored) && \is_string($stored['version'] ?? null) && 1 === preg_match('/^' . self::VERSION . '$/D', $stored['version']) && \is_int($stored['checked_at'] ?? null) ? $stored : null;
    }
}
