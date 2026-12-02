<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Uploaded logos, team photos and contest banners kept in the database too, so they are backed up
 * and written back into new containers.
 */
final class Version20261202140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add asset';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE asset (assetid INT UNSIGNED AUTO_INCREMENT NOT NULL COMMENT 'Asset ID', type VARCHAR(32) NOT NULL COMMENT 'affiliation, team or contest', externalid VARCHAR(255) NOT NULL COMMENT 'External ID of the affiliation, team or contest', extension VARCHAR(4) NOT NULL COMMENT 'File extension: png, jpg or svg', content LONGBLOB NOT NULL COMMENT 'The image(DC2Type:blobtext)', updated DATETIME NOT NULL COMMENT 'When it was uploaded(DC2Type:datetime_immutable)', UNIQUE INDEX type_externalid (type, externalid), PRIMARY KEY(assetid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB COMMENT = 'Uploaded logos, team photos and contest banners'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE asset');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
