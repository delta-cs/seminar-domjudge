<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A forgotten password: the emailed reset token's hash and until when it is valid (#95).
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.password_reset_token_hash and user.password_reset_expires';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE user ADD password_reset_token_hash VARCHAR(64) DEFAULT NULL COMMENT 'SHA-256 of the emailed password reset token', ADD password_reset_expires INT UNSIGNED DEFAULT NULL COMMENT 'Time until which the password reset token is valid'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP password_reset_token_hash, DROP password_reset_expires');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
