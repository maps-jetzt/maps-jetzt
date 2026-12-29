<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\TileCityRepository;
use App\Service\Tiles\TileAreaNotRefreshable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Stadt von criticalmass.in und ob sie gespiegelt wird. Zeiten sind Unix-Zeit
 * wie bei TileAdminInvitation.
 */
#[ORM\Entity(repositoryClass: TileCityRepository::class)]
#[ORM\Table()]
class TileCity
{
    public const int RADIUS_MIN = 5;
    public const int RADIUS_MAX = 100;
    private const int RADIUS_DEFAULT = 15;
    private const int RADIUS_LARGE = 30;
    private const int LARGE_ABOVE = 500_000;
    private const int NEW_FOR = 30 * 86400;
    private const float EARTH_RADIUS = 6371.0;
    /** Bis hierhin reicht die Web-Mercator-Karte. */
    private const float LATITUDE_MAX = 85.05;

    /** Nummer bei criticalmass.in. */
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    #[ORM\Column]
    private int $id;

    #[ORM\Column(length: 255)]
    private string $name;

    /** Bei criticalmass.in; darf Leerzeichen und Umlaute enthalten. */
    #[ORM\Column(length: 255)]
    private string $slug;

    /** Kennung des Gebiets und Dateiname des Archivs. Ändert sich höchstens beim Wählen: wenn dort ein fremdes Archiv liegt. */
    #[ORM\Column(length: 255, unique: true)]
    private string $area;

    #[ORM\Column(nullable: true)]
    private ?float $latitude = null;

    #[ORM\Column(nullable: true)]
    private ?float $longitude = null;

    #[ORM\Column(nullable: true)]
    private ?int $population = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $timezone = null;

    /** In Kilometern; null: nach Einwohnerzahl. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $radius = null;

    /** null: noch nie entschieden. false: abgewählt, das Archiv kann noch da sein. */
    #[ORM\Column(nullable: true)]
    private ?bool $mirrored = null;

    /** Beim letzten Abruf nicht mehr dabei. */
    #[ORM\Column]
    private bool $missing = false;

    /** 0: schon beim ersten Abruf dabei. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $firstSeenAt;

    #[ORM\Column(type: Types::BIGINT)]
    private int $lastSeenAt;

    public function __construct(int $id, string $area, int $firstSeenAt)
    {
        $this->id = $id;
        $this->area = $area;
        $this->firstSeenAt = $firstSeenAt;
    }

    /**
     * Was criticalmass.in nicht (mehr) nennt, bleibt, wie es war: eine Lücke dort soll kein Gebiet verändern.
     *
     * @param array{name: string, slug: string, latitude: ?float, longitude: ?float, population: ?int, timezone: ?string} $data
     */
    public function update(array $data, int $now): void
    {
        $this->name = $data['name'];
        $this->slug = $data['slug'];
        $this->population = $data['population'] ?? $this->population;
        $this->timezone = $data['timezone'] ?? $this->timezone;

        if (null !== $data['latitude'] && null !== $data['longitude']) {
            $this->latitude = $data['latitude'];
            $this->longitude = $data['longitude'];
        }

        $this->markSeen($now);
    }

    public function markSeen(int $now): void
    {
        $this->missing = false;
        $this->lastSeenAt = $now;
    }

    public function markMissing(): void
    {
        $this->missing = true;
    }

    public function mirror(string $area): void
    {
        $this->area = $area;
        $this->mirrored = true;
    }

    public function drop(): void
    {
        $this->mirrored = false;
    }

    public function setRadius(?int $radius): void
    {
        if (null !== $radius && ($radius < self::RADIUS_MIN || $radius > self::RADIUS_MAX)) {
            throw new \InvalidArgumentException('Radius out of range: ' . $radius);
        }

        $this->radius = $radius;
    }

    /**
     * Rechteck um den Kreis, auf fünf Nachkommastellen (etwa ein Meter) nach außen gerundet.
     *
     * @return array{0: float, 1: float, 2: float, 3: float} minLon, minLat, maxLon, maxLat
     *
     * @throws TileAreaNotRefreshable
     */
    public function bbox(): array
    {
        if (null === $this->latitude || null === $this->longitude) {
            throw TileAreaNotRefreshable::noPosition();
        }

        $angle = $this->getEffectiveRadius() / self::EARTH_RADIUS;
        $south = $this->latitude - rad2deg($angle);
        $north = $this->latitude + rad2deg($angle);

        if ($south < -self::LATITUDE_MAX || $north > self::LATITUDE_MAX) {
            throw TileAreaNotRefreshable::atTheEdge();
        }

        // Der Kreis ist nicht auf der Breite seines Mittelpunkts am breitesten, sondern etwas näher am Pol.
        $width = rad2deg(asin(sin($angle) / cos(deg2rad($this->latitude))));

        if ($this->longitude - $width < -180 || $this->longitude + $width > 180) {
            throw TileAreaNotRefreshable::atTheEdge();
        }

        return [
            round($this->longitude - $width, 5, \RoundingMode::NegativeInfinity),
            round($south, 5, \RoundingMode::NegativeInfinity),
            round($this->longitude + $width, 5, \RoundingMode::PositiveInfinity),
            round($north, 5, \RoundingMode::PositiveInfinity),
        ];
    }

    public function getDefaultRadius(): int
    {
        return $this->population > self::LARGE_ABOVE ? self::RADIUS_LARGE : self::RADIUS_DEFAULT;
    }

    public function getEffectiveRadius(): int
    {
        return $this->radius ?? $this->getDefaultRadius();
    }

    public function isNew(): bool
    {
        return $this->firstSeenAt > time() - self::NEW_FOR;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getArea(): string
    {
        return $this->area;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function getPopulation(): ?int
    {
        return $this->population;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function getRadius(): ?int
    {
        return $this->radius;
    }

    public function isMirrored(): ?bool
    {
        return $this->mirrored;
    }

    public function isMissing(): bool
    {
        return $this->missing;
    }

    public function getLastSeenAt(): int
    {
        return $this->lastSeenAt;
    }
}
