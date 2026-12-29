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
        $index = $this->httpClient->request('GET', $this->indexUrl, [
            'headers' => ['User-Agent' => 'maps.jetzt tile mirror (+https://maps.jetzt/)'],
            'timeout' => 20,
            'max_duration' => 120,
        ])->getContent();

        if (0 === preg_match_all('#areas/planet/(\d{8}_\d{6}_pt)/tiles\.pmtiles#', $index, $matches)) {
            throw new \RuntimeException('No planet archive listed in ' . $this->indexUrl);
        }

        $version = max($matches[1]);

        try {
            TileIndexBuilder::writeAtomically($this->dir . '/' . self::FILE, json_encode(['version' => $version, 'checked_at' => time()]) . "\n");
        } catch (\RuntimeException $exception) {
            // Die Auskunft selbst stimmt trotzdem; nur der Adminbereich zeigt weiter den alten Stand.
            $this->logger?->error('Newest planet version not remembered: {message}', ['message' => $exception->getMessage()]);
        }

        return substr($this->indexUrl, 0, (int) strrpos($this->indexUrl, '/')) . '/areas/planet/' . $version . '/tiles.pmtiles';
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

        return \is_array($stored) && \is_string($stored['version'] ?? null) && \is_int($stored['checked_at'] ?? null) ? $stored : null;
    }
}
