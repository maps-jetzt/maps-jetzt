<?php declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Der letzte Auftrag je Gebiet. Weil das Gebiet der Schlüssel ist, kann es keinen
 * zweiten geben. Zeiten sind Unix-Zeit wie bei TileAdminInvitation.
 *
 * Nur das Schema: gelesen und geschrieben wird per SQL in TileQueue.
 */
#[ORM\Entity]
#[ORM\Table()]
class TileJob
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $area;

    /** TileQueue::EXTRACT oder DELETE. */
    #[ORM\Column(length: 10)]
    private string $action;

    /** waiting, running, failed oder done. */
    #[ORM\Column(length: 10)]
    private string $status;

    /** Planet-Stand; null: der neueste, sobald die Warteschlange drankommt. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $version;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $attempts;

    /** Letzter Fehler. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $message;

    #[ORM\Column(type: Types::BIGINT)]
    private int $requestedAt;

    /** Vorher nicht versuchen. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $notBefore;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $startedAt;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $finishedAt;
}
