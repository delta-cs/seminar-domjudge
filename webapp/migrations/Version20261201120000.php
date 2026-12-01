<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A hint per testcase for the teams whose submission fails it (#142).
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add testcase.hint';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE testcase ADD hint LONGTEXT DEFAULT NULL COMMENT 'Hint for teams whose submission fails this testcase'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE testcase DROP hint');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
