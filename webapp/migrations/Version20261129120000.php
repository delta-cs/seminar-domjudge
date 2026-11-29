<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Let a team category restrict the languages its teams can use (#136).
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add many to many relation between team categories and languages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE teamcategorylanguage (categoryid INT UNSIGNED NOT NULL COMMENT \'Team category ID\', langid VARCHAR(32) NOT NULL COMMENT \'Language ID (string)\', INDEX IDX_39CE2D249B32FD3 (categoryid), INDEX IDX_39CE2D242271845 (langid), PRIMARY KEY(categoryid, langid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE teamcategorylanguage ADD CONSTRAINT FK_39CE2D249B32FD3 FOREIGN KEY (categoryid) REFERENCES team_category (categoryid) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teamcategorylanguage ADD CONSTRAINT FK_39CE2D242271845 FOREIGN KEY (langid) REFERENCES language (langid) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE teamcategorylanguage DROP FOREIGN KEY FK_39CE2D249B32FD3');
        $this->addSql('ALTER TABLE teamcategorylanguage DROP FOREIGN KEY FK_39CE2D242271845');
        $this->addSql('DROP TABLE teamcategorylanguage');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
