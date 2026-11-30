<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130141738 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spec 13 : tâches à prévoir (prep_task), moment du repas, réglages des heures, préparations à l\'avance des recettes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE prep_task (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(20) NOT NULL, label VARCHAR(150) NOT NULL, details VARCHAR(300) DEFAULT NULL, due_at DATETIME DEFAULT NULL, lead_minutes INT DEFAULT NULL, auto_key VARCHAR(120) DEFAULT NULL, remind TINYINT NOT NULL, done TINYINT NOT NULL, source VARCHAR(10) NOT NULL, edited TINYINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, session_id INT NOT NULL, session_recipe_id INT DEFAULT NULL, INDEX idx_prep_task_session_due (session_id, due_at), INDEX IDX_E30A7336613FECDF (session_id), INDEX IDX_E30A73361A3AE71E (session_recipe_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE prep_task ADD CONSTRAINT FK_E30A7336613FECDF FOREIGN KEY (session_id) REFERENCES shopping_session (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE prep_task ADD CONSTRAINT FK_E30A73361A3AE71E FOREIGN KEY (session_recipe_id) REFERENCES session_recipe (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE app_user ADD lunch_time VARCHAR(5) DEFAULT \'12:30\' NOT NULL, ADD dinner_time VARCHAR(5) DEFAULT \'19:30\' NOT NULL, ADD evening_hour SMALLINT DEFAULT 19 NOT NULL');
        // Recettes existantes : aucune préparation à l'avance connue.
        $this->addSql('ALTER TABLE recipe ADD advance_prep JSON DEFAULT NULL');
        $this->addSql("UPDATE recipe SET advance_prep = JSON_ARRAY()");
        $this->addSql('ALTER TABLE recipe MODIFY advance_prep JSON NOT NULL');
        $this->addSql('ALTER TABLE session_recipe ADD planned_meal VARCHAR(10) DEFAULT \'dinner\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE prep_task DROP FOREIGN KEY FK_E30A7336613FECDF');
        $this->addSql('ALTER TABLE prep_task DROP FOREIGN KEY FK_E30A73361A3AE71E');
        $this->addSql('DROP TABLE prep_task');
        $this->addSql('ALTER TABLE app_user DROP lunch_time, DROP dinner_time, DROP evening_hour');
        $this->addSql('ALTER TABLE recipe DROP advance_prep');
        $this->addSql('ALTER TABLE session_recipe DROP planned_meal');
    }
}
