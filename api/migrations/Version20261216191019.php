<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216191019 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spec 14 lot 1 : modalités des surgelés (référentiel), mode de courses de la session';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ingredient ADD frozen_min_minutes SMALLINT DEFAULT NULL, ADD frozen_max_minutes SMALLINT DEFAULT NULL, ADD frozen_tip VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE shopping_session ADD shopping VARCHAR(10) DEFAULT \'list\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE ingredient DROP frozen_min_minutes, DROP frozen_max_minutes, DROP frozen_tip');
        $this->addSql('ALTER TABLE shopping_session DROP shopping');
    }
}
