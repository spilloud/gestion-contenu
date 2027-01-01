<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contrôle de publication par Lucy dans Metricool : résultat, date et lien du post';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD publication_check VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE content ADD publication_checked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE content ADD publication_url TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content DROP publication_check');
        $this->addSql('ALTER TABLE content DROP publication_checked_at');
        $this->addSql('ALTER TABLE content DROP publication_url');
    }
}
