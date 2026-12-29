<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tile admin: tile_city, tile_job';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tile_city (
            id INT NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL,
            area VARCHAR(255) NOT NULL,
            latitude DOUBLE PRECISION DEFAULT NULL,
            longitude DOUBLE PRECISION DEFAULT NULL,
            population INT DEFAULT NULL,
            timezone VARCHAR(64) DEFAULT NULL,
            radius SMALLINT DEFAULT NULL,
            mirrored BOOLEAN DEFAULT NULL,
            missing BOOLEAN NOT NULL,
            first_seen_at BIGINT NOT NULL,
            last_seen_at BIGINT NOT NULL
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_269100ADD7943D68 ON tile_city (area)');
        $this->addSql('CREATE TABLE tile_job (
            area VARCHAR(255) NOT NULL PRIMARY KEY,
            action VARCHAR(10) NOT NULL,
            status VARCHAR(10) NOT NULL,
            version VARCHAR(40) DEFAULT NULL,
            attempts SMALLINT NOT NULL,
            message TEXT DEFAULT NULL,
            requested_at BIGINT NOT NULL,
            not_before BIGINT NOT NULL,
            started_at BIGINT DEFAULT NULL,
            finished_at BIGINT DEFAULT NULL
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tile_city');
        $this->addSql('DROP TABLE tile_job');
    }
}
