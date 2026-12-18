<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216214331 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE odr_data_type_special_fields CHANGE sort_desc sort_desc INT NOT NULL');
        $this->addSql('ALTER TABLE odr_theme_data_type ADD COLUMN collapsed TINYINT(1) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE odr_data_type_special_fields CHANGE sort_desc sort_desc TINYINT(1) NOT NULL');
        $this->addSql('ALTER TABLE odr_theme_data_type DROP COLUMN collapsed');
    }
}
