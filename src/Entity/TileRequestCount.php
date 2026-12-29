<?php declare(strict_types=1);

namespace App\Entity;

use App\Service\Tiles\TileRequestLog;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Kachelanfragen je Tag (UTC), Gebiet und Zoomstufe. Anfragen, die kein Archiv
 * beantworten konnte, stehen unter TileRequestLog::UPSTREAM.
 *
 * Nur das Schema: geschrieben wird per SQL in TileRequestImporter, gelesen in
 * TileStatistics.
 */
#[ORM\Entity]
#[ORM\Table()]
#[ORM\UniqueConstraint(columns: ['day', 'area', 'zoom'])]
class TileRequestCount
{
    // BIGINT, weil auch ein Upsert, der nur hochzählt, jedes Mal eine Nummer verbraucht.
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private int $id;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\Column(length: 255)]
    private string $area;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $zoom;

    #[ORM\Column(type: Types::BIGINT)]
    private int $requests;

    /** Kennung der zuletzt eingerechneten Datei: dieselbe Datei zählt in einer Zeile nie zweimal. */
    #[ORM\Column(length: 16)]
    private string $lastBatch;
}
