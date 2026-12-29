<?php declare(strict_types=1);

namespace App\Tests\Tiles {
    /**
     * Gibt TileExtractor einen vollen Datenträger vor.
     */
    final class FakeDisk
    {
        /** @var list<float> Antworten der Reihe nach, die letzte bleibt; leer: die echten */
        public static array $free = [];

        public static function free(string $directory): float|false
        {
            return \count(self::$free) > 1 ? array_shift(self::$free) : self::$free[0] ?? disk_free_space($directory);
        }
    }
}

namespace App\Service\Tiles {
    use App\Tests\Tiles\FakeDisk;

    /**
     * Ohne "\" sucht PHP eine Funktion zuerst im Namensraum des Aufrufers. Muss vor dem ersten Aufruf da sein, daher in tests/bootstrap.php.
     */
    function disk_free_space(string $directory): float|false
    {
        return FakeDisk::free($directory);
    }
}
