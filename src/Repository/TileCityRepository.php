<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\TileCity;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * @extends ServiceEntityRepository<TileCity>
 */
class TileCityRepository extends ServiceEntityRepository
{
    public const array FILTERS = ['all', 'mirrored', 'new', 'dropped', 'missing'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TileCity::class);
    }

    /**
     * In PHP statt in SQL: bei einigen hundert Städten kostet das nichts, und Suche und Reihenfolge
     * hängen nicht davon ab, wie die Datenbank Umlaute behandelt.
     *
     * @return list<TileCity>
     */
    public function search(string $query, string $filter): array
    {
        $words = preg_split('/\s+/u', mb_strtolower($query), flags: \PREG_SPLIT_NO_EMPTY) ?: [];
        $slugger = new AsciiSlugger('de');
        $found = [];

        foreach ($this->findAll() as $city) {
            $text = mb_strtolower($city->getName() . ' ' . $city->getSlug() . ' ' . $city->getArea() . ' ' . $city->getTimezone());

            if (self::matches($city, $filter) && array_all($words, static fn (string $word): bool => str_contains($text, $word))) {
                $found[] = [$slugger->slug($city->getName())->lower()->toString(), $city->getId(), $city];
            }
        }

        usort($found, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($found, 2);
    }

    /**
     * @return array<string, int> Filter => Anzahl der Städte
     */
    public function counts(): array
    {
        $cities = $this->findAll();

        return array_combine(self::FILTERS, array_map(static fn (string $filter): int => \count(array_filter($cities, static fn (TileCity $city): bool => self::matches($city, $filter))), self::FILTERS));
    }

    /**
     * @return array<string, TileCity> Gebiet => Stadt, nur Städte, die gewählt sind oder es waren
     */
    public function decided(): array
    {
        $cities = $this->createQueryBuilder('c')->where('c.mirrored IS NOT NULL')->getQuery()->getResult();

        return array_combine(array_map(static fn (TileCity $city): string => $city->getArea(), $cities), $cities);
    }

    public function lastSync(): ?int
    {
        $time = $this->createQueryBuilder('c')->select('MAX(c.lastSeenAt)')->getQuery()->getSingleScalarResult();

        return null === $time ? null : (int) $time;
    }

    private static function matches(TileCity $city, string $filter): bool
    {
        return match ($filter) {
            'mirrored' => true === $city->isMirrored(),
            'new' => $city->isNew(),
            'dropped' => false === $city->isMirrored(),
            'missing' => $city->isMissing(),
            default => true,
        };
    }
}
