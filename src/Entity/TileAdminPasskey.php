<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\TileAdminPasskeyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Ein Passkey für den Adminbereich des Kachel-Spiegels.
 *
 * Es gibt kein Konto darüber: angemeldet ist, wer einen dieser Passkeys hat, und
 * die Sitzung hängt an genau diesem einen. Wird er entfernt, endet sie mit der
 * nächsten Anfrage.
 */
#[ORM\Entity(repositoryClass: TileAdminPasskeyRepository::class)]
#[ORM\Table()]
class TileAdminPasskey implements UserInterface
{
    public const int NAME_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Base64url wie im Browser; WebAuthn erlaubt bis zu 1023 Byte. */
    #[ORM\Column(length: 1364, unique: true)]
    private string $credentialId;

    #[ORM\Column(length: self::NAME_LENGTH)]
    private string $name;

    /** CredentialRecord als JSON: öffentlicher Schlüssel, Zähler, Herkunft. */
    #[ORM\Column(type: Types::TEXT)]
    private string $record;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(string $credentialId, string $name, string $record)
    {
        $this->credentialId = $credentialId;
        $this->name = $name;
        $this->record = $record;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRecord(): string
    {
        return $this->record;
    }

    public function markUsed(string $record): void
    {
        $this->record = $record;
        $this->lastUsedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getUserIdentifier(): string
    {
        return $this->credentialId;
    }

    public function getRoles(): array
    {
        return ['ROLE_TILES_ADMIN'];
    }
}
