<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Doctrine\DBAL\Connection;

/**
 * Aufträge an app:tiles:work. Der Adminbereich trägt nur ein: ausschneiden und löschen
 * darf er nicht selbst, denn der Webserver hat im Kachelverzeichnis kein Schreibrecht.
 *
 * Es gibt je Gebiet eine Zeile (siehe TileJob). Abarbeiten darf nur, wer die Sperre aus
 * app:tiles:work hält; deshalb gehört jeder "laufende" Auftrag, den recover() findet, zu
 * einem abgebrochenen Lauf.
 */
final class TileQueue
{
    public const string EXTRACT = 'extract';
    public const string DELETE = 'delete';
    public const int MAX_ATTEMPTS = 3;
    /** Als Zahl der Versuche: nach diesem kommt keiner mehr, siehe cancel(). */
    private const int CANCELLED = self::MAX_ATTEMPTS + 1;
    /** Sekunden bis zum zweiten und bis zum dritten Versuch. */
    private const array RETRY_AFTER = [1 => 600, 2 => 3600];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Ein wartender Auftrag bekommt den neuen Stand, statt sich zu verdoppeln.
     *
     * @return bool false: das Gebiet ist gerade in Arbeit, der Auftrag wurde nicht angenommen
     */
    public function request(string $area, ?string $version, string $action = self::EXTRACT): bool
    {
        if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $area)) {
            throw new \InvalidArgumentException('Invalid slug: ' . $area);
        }

        return 1 === (int) $this->connection->executeStatement(<<<'SQL'
            INSERT INTO tile_job (area, action, status, version, attempts, requested_at, not_before) VALUES (?, ?, 'waiting', ?, 0, ?, ?)
            ON CONFLICT (area) DO UPDATE
            SET action = excluded.action, status = 'waiting', version = excluded.version, attempts = 0, message = NULL,
                requested_at = excluded.requested_at, not_before = excluded.not_before, started_at = NULL, finished_at = NULL
            WHERE tile_job.status <> 'running'
            SQL, [$area, $action, $version, time(), time()]);
    }

    /**
     * Was noch nicht läuft, findet nicht mehr statt; was läuft, darf fertig werden, wird aber nicht wiederholt.
     */
    public function cancel(string $area): void
    {
        $this->connection->executeStatement("UPDATE tile_job SET attempts = ? WHERE area = ? AND status = 'running'", [self::CANCELLED, $area]);
        $this->connection->executeStatement("DELETE FROM tile_job WHERE area = ? AND status IN ('waiting', 'failed')", [$area]);
    }

    /**
     * @return array<string, array<string, mixed>> Gebiet => Auftrag
     */
    public function all(): array
    {
        return array_column($this->connection->fetchAllAssociative('SELECT * FROM tile_job'), null, 'area');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $area): ?array
    {
        return $this->connection->fetchAssociative('SELECT * FROM tile_job WHERE area = ?', [$area]) ?: null;
    }

    /**
     * Nimmt den ältesten fälligen Auftrag in Arbeit.
     *
     * @return array<string, mixed>|null
     */
    public function next(): ?array
    {
        while (false !== $area = $this->connection->fetchOne("SELECT area FROM tile_job WHERE status = 'waiting' AND not_before <= ? ORDER BY requested_at, area LIMIT 1", [time()])) {
            // Zwischen den beiden Anweisungen kann der Auftrag zurückgezogen worden sein.
            if (1 === (int) $this->connection->executeStatement("UPDATE tile_job SET status = 'running', attempts = attempts + 1, started_at = ?, finished_at = NULL WHERE area = ? AND status = 'waiting'", [time(), $area])) {
                return $this->find((string) $area);
            }
        }

        return null;
    }

    public function finish(string $area): void
    {
        $this->connection->executeStatement("UPDATE tile_job SET status = 'done', message = NULL, finished_at = ? WHERE area = ?", [time(), $area]);
    }

    public function remove(string $area): void
    {
        $this->connection->executeStatement('DELETE FROM tile_job WHERE area = ?', [$area]);
    }

    /**
     * @param bool $retry false: ein neuer Versuch änderte nichts
     *
     * @return bool ob es noch einen Versuch gibt
     */
    public function fail(string $area, string $message, bool $retry = true): bool
    {
        $attempts = (int) $this->connection->fetchOne('SELECT attempts FROM tile_job WHERE area = ?', [$area]);

        if (self::CANCELLED === $attempts) {
            $this->remove($area);

            return false;
        }

        $retry = $retry && $attempts < self::MAX_ATTEMPTS;
        $this->connection->executeStatement(
            'UPDATE tile_job SET status = ?, message = ?, not_before = ?, finished_at = ? WHERE area = ?',
            [$retry ? 'waiting' : 'failed', self::clean($message), time() + (self::RETRY_AFTER[$attempts] ?? 0), time(), $area],
        );

        return $retry;
    }

    /**
     * Zurück in die Schlange, ohne dass der Versuch zählt: es lag nicht am Gebiet.
     */
    public function release(string $area, string $message): void
    {
        $this->connection->executeStatement('DELETE FROM tile_job WHERE area = ? AND attempts = ?', [$area, self::CANCELLED]);
        $this->connection->executeStatement("UPDATE tile_job SET status = 'waiting', attempts = attempts - 1, message = ? WHERE area = ?", [self::clean($message), $area]);
    }

    /**
     * Aufträge eines abgebrochenen Laufs. Der Versuch zählt: ein Gebiet, das den Lauf jedes Mal umbringt, soll nicht ewig wiederkommen.
     *
     * @return list<string>
     */
    public function recover(): array
    {
        $areas = array_map(strval(...), $this->connection->fetchFirstColumn("SELECT area FROM tile_job WHERE status = 'running'"));

        foreach ($areas as $area) {
            $this->fail($area, 'The run was aborted.');
            // Ein Neustart des Servers ist kein Grund zu warten.
            $this->connection->executeStatement('UPDATE tile_job SET not_before = ? WHERE area = ?', [time(), $area]);
        }

        return $areas;
    }

    /**
     * Alles, was mit diesem Stand noch aussteht, bekommt denselben anderen: eine Runde bleibt bei einem Stand.
     */
    public function replaceVersion(?string $old, string $new): void
    {
        $this->connection->executeStatement(
            "UPDATE tile_job SET version = ? WHERE action = 'extract' AND status IN ('waiting', 'running') AND " . (null === $old ? 'version IS NULL' : 'version = ?'),
            null === $old ? [$new] : [$new, $old],
        );
    }

    /**
     * Fehlertexte enthalten, was go-pmtiles ausgegeben hat; PostgreSQL nimmt nur gültiges UTF-8 ohne Nullbyte.
     */
    private static function clean(string $message): string
    {
        return mb_substr(trim((string) preg_replace('/\p{C}+/u', ' ', mb_scrub($message, 'UTF-8'))), 0, 1000);
    }
}
