<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'match_sources: start of a streak of failed feed fetches and the time of the next attempt.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE match_sources ADD feed_failing_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE match_sources ADD feed_retry_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE match_sources DROP feed_failing_since');
        $this->addSql('ALTER TABLE match_sources DROP feed_retry_at');
    }
}
