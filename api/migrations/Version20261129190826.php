<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129190826 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spec 11 E+F : variantes de recettes, date prévue, inventaire congelé';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE inventory_item ADD frozen TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE recipe ADD source VARCHAR(10) DEFAULT \'ai\' NOT NULL, ADD parent_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE recipe ADD CONSTRAINT FK_DA88B137727ACA70 FOREIGN KEY (parent_id) REFERENCES recipe (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_DA88B137727ACA70 ON recipe (parent_id)');
        $this->addSql('ALTER TABLE session_recipe ADD planned_date DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE inventory_item DROP frozen');
        $this->addSql('ALTER TABLE recipe DROP FOREIGN KEY FK_DA88B137727ACA70');
        $this->addSql('DROP INDEX IDX_DA88B137727ACA70 ON recipe');
        $this->addSql('ALTER TABLE recipe DROP source, DROP parent_id');
        $this->addSql('ALTER TABLE session_recipe DROP planned_date');
    }
}
