<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Légende par Lucy : motif quand elle ne peut pas répondre';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD caption_error VARCHAR(500) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content DROP caption_error');
    }
}
