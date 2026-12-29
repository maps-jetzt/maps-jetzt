<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\TileAdminInvitationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Einmal-Link, mit dem sich ohne Anmeldung ein Passkey registrieren lässt.
 * Gespeichert ist nur der Hash: wer die Datenbank liest, hat damit keinen Link.
 */
#[ORM\Entity(repositoryClass: TileAdminInvitationRepository::class)]
#[ORM\Table()]
class TileAdminInvitation
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $tokenHash;

    /** Unix-Zeit: Kommandozeile und Webserver können verschiedene Zeitzonen eingestellt haben. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $expiresAt;

    public function __construct(string $tokenHash, int $expiresAt)
    {
        $this->tokenHash = $tokenHash;
        $this->expiresAt = $expiresAt;
    }
}
