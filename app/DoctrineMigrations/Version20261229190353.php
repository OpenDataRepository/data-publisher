<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * API refresh tokens (gesdinet/jwt-refresh-token-bundle): one row per signed-in API client,
 * holding a hash of the token, the user it belongs to and when it expires.
 */
final class Version20261229190353 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'API refresh tokens table (refresh_tokens)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE refresh_tokens (id INT AUTO_INCREMENT NOT NULL, refresh_token VARCHAR(128) NOT NULL, username VARCHAR(255) NOT NULL, valid DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX UNIQ_9BACE7E1C74F2195 (refresh_token), PRIMARY KEY(id)) DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE refresh_tokens');
    }
}
