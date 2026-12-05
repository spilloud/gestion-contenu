<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Texte du prompteur sur les vidéos (content.video_prompter_text)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD video_prompter_text TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content DROP video_prompter_text');
    }
}
