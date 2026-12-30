<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Approve in the browser" API logins (DeviceLoginController): one short-lived row per login an
 * API client such as an AI agent has asked for, holding a hash of its device code, the code the
 * person sees, and who allowed it.
 */
final class Version20261230200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'API device logins table (api_device_logins)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE api_device_logins (id INT AUTO_INCREMENT NOT NULL, device_code_hash VARCHAR(64) NOT NULL, user_code VARCHAR(9) NOT NULL, client_name VARCHAR(100) DEFAULT NULL, status VARCHAR(10) NOT NULL, user_id INT DEFAULT NULL, created DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', expires DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', last_poll DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX UNIQ_7D6E1333DCB31CE8 (device_code_hash), INDEX idx_api_device_logins_user_code (user_code), PRIMARY KEY(id)) DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE api_device_logins');
    }
}
