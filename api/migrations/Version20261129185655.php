<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129185655 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spec 11 C+D : garde-manger, conditionnements, statut des articles, fin des courses';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE pantry_item (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(100) NOT NULL, kind VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL, quantity DOUBLE PRECISION DEFAULT NULL, unit VARCHAR(10) DEFAULT NULL, expires_at DATE DEFAULT NULL, source VARCHAR(10) NOT NULL, updated_at DATETIME NOT NULL, user_id INT NOT NULL, ingredient_id INT DEFAULT NULL, INDEX idx_pantry_user_kind (user_id, kind), INDEX IDX_C4FD761EA76ED395 (user_id), INDEX IDX_C4FD761E933FE08C (ingredient_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE pantry_item ADD CONSTRAINT FK_C4FD761EA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE pantry_item ADD CONSTRAINT FK_C4FD761E933FE08C FOREIGN KEY (ingredient_id) REFERENCES ingredient (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE ingredient ADD pack_size DOUBLE PRECISION DEFAULT NULL, ADD pack_unit VARCHAR(10) DEFAULT NULL, ADD pack_name VARCHAR(20) DEFAULT NULL, ADD needs_thaw TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE shopping_list ADD status VARCHAR(10) DEFAULT \'active\' NOT NULL, ADD finished_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE shopping_list_item ADD status VARCHAR(10) DEFAULT \'to_buy\' NOT NULL, ADD covered_reason VARCHAR(10) DEFAULT NULL, ADD purchase JSON DEFAULT NULL, ADD used JSON DEFAULT NULL, ADD leftover JSON DEFAULT NULL');
        // Coches existantes : « dans le caddie » ; articles déjà couverts : par l'inventaire (seule raison avant la v2).
        $this->addSql('UPDATE shopping_list_item SET status = \'in_cart\' WHERE checked = 1');
        $this->addSql('UPDATE shopping_list_item SET covered_reason = \'inventory\' WHERE covered_by_inventory = 1');
        $this->addSql('ALTER TABLE shopping_list_item DROP checked');
        $this->addSql('ALTER TABLE shopping_session ADD pantry_check_asked TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE pantry_item DROP FOREIGN KEY FK_C4FD761EA76ED395');
        $this->addSql('ALTER TABLE pantry_item DROP FOREIGN KEY FK_C4FD761E933FE08C');
        $this->addSql('DROP TABLE pantry_item');
        $this->addSql('ALTER TABLE ingredient DROP pack_size, DROP pack_unit, DROP pack_name, DROP needs_thaw');
        $this->addSql('ALTER TABLE shopping_list DROP status, DROP finished_at');
        $this->addSql('ALTER TABLE shopping_list_item ADD checked TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('UPDATE shopping_list_item SET checked = 1 WHERE status = \'in_cart\'');
        $this->addSql('ALTER TABLE shopping_list_item DROP status, DROP covered_reason, DROP purchase, DROP used, DROP leftover');
        $this->addSql('ALTER TABLE shopping_session DROP pantry_check_asked');
    }
}
