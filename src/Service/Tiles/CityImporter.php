<?php declare(strict_types=1);

namespace App\Service\Tiles;

use App\Entity\TileCity;
use App\Repository\TileCityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Holt die Städte von criticalmass.in. Alles dort ist fremde Eingabe: übernommen wird nur, was die
 * erwartete Form hat, und eine unglaubwürdige Antwort ändert gar nichts.
 */
final class CityImporter
{
    /** 743 Städte sind 240 KB. Als PHP-Array kann das Sechzigfache daraus werden, und das muss in memory_limit passen. */
    private const int MAX_BYTES = 1 << 20;
    /** So viele Stellen nehmen die Adressen im Adminbereich. */
    private const int MAX_ID = 999_999_999;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly TileCityRepository $cities,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%tiles.city_list%')]
        private readonly string $url,
    ) {
    }

    /**
     * @param bool $force auch dann, wenn über die Hälfte der bekannten Städte fehlt
     *
     * @return array{total: int, new: int, missing: int, skipped: int}
     */
    public function import(bool $force = false): array
    {
        $response = $this->httpClient->request('GET', $this->url, [
            'headers' => ['User-Agent' => 'tile-mirror/1.0', 'Accept' => 'application/json'],
            'timeout' => 15,
            'max_duration' => 45,
            'max_redirects' => 3,
            'buffer' => false,
        ]);
        // Wirft bei einem Fehlerstatus.
        $response->getHeaders();
        $json = '';

        // Stückweise und ausgepackt gezählt: aus wenigen KB gzip können hunderte MB werden.
        foreach ($this->httpClient->stream($response) as $chunk) {
            $json .= $chunk->getContent();

            if (\strlen($json) > self::MAX_BYTES) {
                $response->cancel();

                throw new \RuntimeException('The city list is too large.');
            }
        }

        $entries = json_decode($json, true);

        if (!\is_array($entries)) {
            throw new \RuntimeException('The answer is not a JSON list.');
        }

        $valid = [];
        $skipped = [];

        foreach ($entries as $entry) {
            $id = \is_array($entry) ? $entry['id'] ?? null : null;
            $id = \is_int($id) && $id > 0 && $id <= self::MAX_ID ? $id : null;
            $data = null === $id ? null : self::read($entry);

            if (null !== $data) {
                $valid[$id] = $data;
            } else {
                $skipped[] = $id;
            }
        }

        if (!array_is_list($entries) || [] === $valid) {
            throw new \RuntimeException('The answer contains no usable city, nothing was changed.');
        }

        try {
            return $this->entityManager->wrapInTransaction(function () use ($valid, $skipped, $force): array {
                $now = time();
                $known = array_column(array_map(static fn (TileCity $city): array => [$city->getId(), $city], $this->cities->findAll()), 1, 0);
                $present = \count(array_filter($known, static fn (TileCity $city): bool => !$city->isMissing()));

                if (!$force && 2 * \count(array_intersect_key($valid, $known)) < $present) {
                    throw new \RuntimeException(\sprintf('The answer contains only %d of %d known cities, nothing was changed. If that is right, run app:tiles:cities --force.', \count(array_intersect_key($valid, $known)), $present));
                }

                $areas = array_fill_keys(array_map(static fn (TileCity $city): string => $city->getArea(), $known), true);
                $new = $missing = 0;

                foreach ($valid as $id => $data) {
                    if (!isset($known[$id])) {
                        // Beim allerersten Abruf ist nichts "neu".
                        $city = new TileCity($id, $area = self::freeArea($data['slug'], $id, $areas), [] === $known ? 0 : $now);
                        $areas[$area] = true;
                        $this->entityManager->persist($city);
                        ++$new;
                    }

                    ($known[$id] ?? $city)->update($data, $now);
                }

                foreach (array_diff_key($known, $valid) as $id => $city) {
                    // Unbrauchbar übertragen ist nicht verschwunden.
                    if (\in_array($id, $skipped, true)) {
                        $city->markSeen($now);
                    } else {
                        $city->markMissing();
                        ++$missing;
                    }
                }

                return ['total' => \count($valid), 'new' => $new, 'missing' => $missing, 'skipped' => \count($skipped)];
            });
        } catch (UniqueConstraintViolationException) {
            throw new \RuntimeException('Another run was adding the same cities, nothing was changed. Try again.');
        }
    }

    /**
     * @param array<mixed> $entry
     *
     * @return array{name: string, slug: string, latitude: ?float, longitude: ?float, population: ?int, timezone: ?string}|null
     */
    private static function read(array $entry): ?array
    {
        $text = static fn (mixed $value): string => \is_string($value) ? mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value)), 0, 255) : '';
        $name = $text($entry['name'] ?? null);
        $slug = $text(\is_array($entry['main_slug'] ?? null) ? $entry['main_slug']['slug'] ?? null : null);

        if ('' === $name || '' === $slug) {
            return null;
        }

        $latitude = $entry['latitude'] ?? null;
        $longitude = $entry['longitude'] ?? null;
        $population = $entry['city_population'] ?? null;
        $timezone = $text($entry['timezone'] ?? null);
        // 0/0 steht dort für "nicht eingetragen" und liegt im Atlantik.
        $located = (\is_int($latitude) || \is_float($latitude)) && (\is_int($longitude) || \is_float($longitude))
            && abs($latitude) <= 90 && abs($longitude) <= 180 && (0.0 !== (float) $latitude || 0.0 !== (float) $longitude);

        return [
            'name' => $name,
            'slug' => $slug,
            'latitude' => $located ? (float) $latitude : null,
            'longitude' => $located ? (float) $longitude : null,
            // Auch 0 heißt dort "unbekannt".
            'population' => \is_int($population) && $population > 0 && $population <= 100_000_000 ? $population : null,
            'timezone' => 1 === preg_match('#^[A-Za-z0-9_+/-]{1,64}$#D', $timezone) ? $timezone : null,
        ];
    }

    /**
     * Macht aus "new york" oder "luleå" eine Kennung, die als Dateiname taugt und noch frei ist.
     *
     * @param array<string, true> $taken
     */
    private static function freeArea(string $slug, int $id, array $taken): string
    {
        $area = substr(new AsciiSlugger('de')->slug($slug)->lower()->toString(), 0, 100);

        if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $area)) {
            $area = 'city';
        }

        while (isset($taken[$area])) {
            $area .= '-' . $id;
        }

        return $area;
    }
}
