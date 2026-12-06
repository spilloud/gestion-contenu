<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statut vidéo « Sous-titres à faire » (sous-titres automatiques SubMagic par Lucy)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO status (name, color, sort_order, workflow)
            SELECT 'Sous-titres à faire', 'orange', 160, 'video'
            WHERE NOT EXISTS (SELECT 1 FROM status WHERE name = 'Sous-titres à faire')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE content SET status_id = (SELECT id FROM status WHERE name = 'Montage à faire')
            WHERE status_id = (SELECT id FROM status WHERE name = 'Sous-titres à faire')");
        $this->addSql("DELETE FROM status WHERE name = 'Sous-titres à faire'");
    }
}
