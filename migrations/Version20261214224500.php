<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214224500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'match_sources.feed_rate_limited_since: start of the current streak of HTTP 429 answers.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE match_sources ADD feed_rate_limited_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE match_sources DROP feed_rate_limited_since');
    }
}
