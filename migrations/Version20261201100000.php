<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Jeton d\'écriture séparé pour l\'API Lucy (ai_api_config.write_api_token)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_api_config ADD write_api_token VARCHAR(512) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_api_config DROP write_api_token');
    }
}
