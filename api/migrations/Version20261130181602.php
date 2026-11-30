<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130181602 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spec 13 : tâches auto supprimées volontairement, mémorisées par recette de session';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE session_recipe ADD dismissed_prep JSON DEFAULT NULL');
        $this->addSql('UPDATE session_recipe SET dismissed_prep = JSON_ARRAY()');
        $this->addSql('ALTER TABLE session_recipe MODIFY dismissed_prep JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE session_recipe DROP dismissed_prep');
    }
}
