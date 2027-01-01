<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Visuel sur la fiche et légende proposée par Lucy (brief, demande, proposition)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD caption_brief TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE content ADD caption_requested_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE content ADD caption_proposal TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE content ADD caption_proposed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE content ADD visual_filename VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content DROP caption_brief');
        $this->addSql('ALTER TABLE content DROP caption_requested_at');
        $this->addSql('ALTER TABLE content DROP caption_proposal');
        $this->addSql('ALTER TABLE content DROP caption_proposed_at');
        $this->addSql('ALTER TABLE content DROP visual_filename');
    }
}
