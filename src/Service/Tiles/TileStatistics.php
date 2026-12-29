<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Doctrine\DBAL\Connection;

/**
 * Liest, wie oft Kacheln angefragt wurden. Kennt nur, was app:tiles:stats-flush
 * schon übertragen hat.
 */
final class TileStatistics
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param int $days einschließlich heute (UTC)
     *
     * @return array<string, int> Gebiet => Anfragen, häufigste zuerst; TileRequestLog::UPSTREAM für Umleitungen
     */
    public function totals(int $days): array
    {
        $totals = array_map(array_sum(...), $this->totalsByZoom($days));
        arsort($totals);

        return $totals;
    }

    /**
     * @return array<string, array<int, int>> Gebiet => Zoomstufe => Anfragen
     */
    public function totalsByZoom(int $days): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT area, zoom, SUM(requests) FROM tile_request_count WHERE day >= ? GROUP BY area, zoom ORDER BY area, zoom',
            [gmdate('Y-m-d', time() - ($days - 1) * 86400)],
        );
        $totals = [];

        foreach ($rows as [$area, $zoom, $requests]) {
            $totals[$area][(int) $zoom] = (int) $requests;
        }

        return $totals;
    }
}
