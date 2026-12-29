<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Findet das neueste Planet-Archiv von OpenFreeMap.
 *
 * OpenFreeMap legt jeden Stand unter areas/planet/<Stand>/ ab und führt alle
 * Dateien in files.txt. Der Stand (z. B. 20261227_080001_pt) sortiert als Text
 * zeitlich, der größte ist der neueste.
 */
final class PlanetLocator
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%tiles.planet_index%')]
        private readonly string $indexUrl,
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

        return substr($this->indexUrl, 0, (int) strrpos($this->indexUrl, '/')) . '/areas/planet/' . max($matches[1]) . '/tiles.pmtiles';
    }
}
