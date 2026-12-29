<?php declare(strict_types=1);

namespace App\Service\Tiles;

use App\Entity\TileCity;
use App\Repository\TileCityRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Städte für den Spiegel auswählen und abwählen.
 */
final class CityMirror
{
    public function __construct(
        private readonly TileCityRepository $cities,
        private readonly EntityManagerInterface $entityManager,
        private readonly TileQueue $queue,
        private readonly PlanetLocator $planet,
        private readonly TileIndexBuilder $builder,
        private readonly TileIndex $index,
    ) {
    }

    /**
     * Wählt die Städte und fordert ihre Archive an, alle mit demselben Planet-Stand.
     *
     * @param list<TileCity> $cities
     *
     * @return array{chosen: int, refused: array<string, string>} Name => Grund
     */
    public function choose(array $cities): array
    {
        return $this->entityManager->wrapInTransaction(function () use ($cities): array {
            $version = $this->planet->lastKnown()['version'] ?? null;
            $result = ['chosen' => 0, 'refused' => []];

            foreach ($cities as $city) {
                if (true === $city->isMirrored()) {
                    continue;
                }

                try {
                    $city->bbox();
                } catch (TileAreaNotRefreshable $exception) {
                    $result['refused'][$city->getName()] = $exception->german;
                    continue;
                }

                $area = $this->freeArea($city);

                // Ein laufender Ausschnitt nähme noch den alten Umkreis, ein laufendes Löschen das Archiv gleich wieder weg.
                if (!$this->queue->request($area, $version)) {
                    $result['refused'][$city->getName()] = 'Das Gebiet ist gerade in Arbeit. Bitte danach noch einmal versuchen.';
                    continue;
                }

                $city->mirror($area);
                // Die nächste Stadt der Auswahl fragt in der Datenbank, welche Kennungen vergeben sind.
                $this->entityManager->flush();
                ++$result['chosen'];
            }

            return $result;
        });
    }

    /**
     * Das Archiv bleibt, wo es ist, und wird weiter ausgeliefert.
     *
     * @param list<TileCity> $cities
     */
    public function drop(array $cities): int
    {
        return $this->entityManager->wrapInTransaction(function () use ($cities): int {
            $dropped = array_filter($cities, static fn (TileCity $city): bool => true === $city->isMirrored());

            foreach ($dropped as $city) {
                $city->drop();
                $this->queue->cancel($city->getArea());
            }

            return \count($dropped);
        });
    }

    /**
     * Gibt es ein Archiv, das zu dieser Stadt gehört? Ein von Hand ausgeschnittenes gleichen Namens zählt
     * nur, wenn seine Begleitdatei die Stadt nennt.
     */
    public function hasArchive(TileCity $city): bool
    {
        return is_file($this->index->archivePath($city->getArea())) && !$this->isForeign($city, $city->getArea());
    }

    /**
     * Nennt die Begleitdatei jemand anderen? Fehlt sie, kann auch ein Löschen auf halbem Weg abgebrochen sein.
     */
    public function isReplacedByForeign(TileCity $city): bool
    {
        return null !== $this->builder->readSidecar($city->getArea()) && $this->isForeign($city, $city->getArea());
    }

    /**
     * Ein Archiv, das nicht zu dieser Stadt gehört ("world", "germany"), darf sie nicht überschreiben.
     */
    private function freeArea(TileCity $city): string
    {
        $area = $city->getArea();

        while ($this->isForeign($city, $area) || ($area !== $city->getArea() && null !== $this->cities->findOneBy(['area' => $area]))) {
            $area .= '-' . $city->getId();
        }

        return $area;
    }

    private function isForeign(TileCity $city, string $area): bool
    {
        // Solange die Stadt gewählt ist, gehört ihr die Kennung. Danach kann jemand darunter etwas anderes ausgeschnitten haben.
        if (true === $city->isMirrored() && $area === $city->getArea()) {
            return false;
        }

        $sidecar = $this->builder->readSidecar($area);

        if (null === $sidecar && !is_file($this->index->archivePath($area))) {
            return false;
        }

        $owner = $sidecar['criticalmass'] ?? null;

        return !\is_array($owner) || (null !== ($owner['id'] ?? null) ? $owner['id'] !== $city->getId() : ($owner['slug'] ?? null) !== $city->getSlug());
    }
}
