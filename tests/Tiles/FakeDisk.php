<?php declare(strict_types=1);

namespace App\Tests\Tiles;

/**
 * Gibt TileExtractor einen vollen Datenträger vor: disk_free_space() ohne "\" sucht PHP zuerst im
 * Namensraum des Aufrufers, dort legt install() eine eigene ab.
 */
final class FakeDisk
{
    /** @var list<float> Antworten der Reihe nach, die letzte bleibt; leer: die echten */
    public static array $free = [];

    public static function install(): void
    {
        if (!\function_exists('App\Service\Tiles\disk_free_space')) {
            eval('namespace App\Service\Tiles; function disk_free_space(string $directory): float|false { return \App\Tests\Tiles\FakeDisk::free($directory); }');
        }
    }

    public static function free(string $directory): float|false
    {
        return \count(self::$free) > 1 ? array_shift(self::$free) : self::$free[0] ?? disk_free_space($directory);
    }
}
