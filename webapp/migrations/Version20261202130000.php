<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Blog images in the database instead of the media directory: the blog_media table, and blog posts
 * point to their thumbnail there. Existing files are imported by bin/console app:blog:import-media.
 */
final class Version20261202130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add blog_media and blog_post.thumbnail_mediaid';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE blog_media (mediaid INT UNSIGNED AUTO_INCREMENT NOT NULL COMMENT 'Blog media ID', hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the content', mime_type VARCHAR(32) NOT NULL COMMENT 'Image type, e.g. image/webp', content LONGBLOB NOT NULL COMMENT 'The image(DC2Type:blobtext)', created DATETIME NOT NULL COMMENT 'When it was stored(DC2Type:datetime_immutable)', UNIQUE INDEX hash (hash), PRIMARY KEY(mediaid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB COMMENT = 'Images of the blog'");
        $this->addSql("ALTER TABLE blog_post ADD thumbnail_mediaid INT UNSIGNED DEFAULT NULL COMMENT 'Blog media ID', CHANGE thumbnail_file_name thumbnail_file_name VARCHAR(255) DEFAULT NULL COMMENT 'Thumbnail file name, from before thumbnails moved into blog_media'");
        $this->addSql('ALTER TABLE blog_post ADD CONSTRAINT FK_BA5AE01D90F9BA77 FOREIGN KEY (thumbnail_mediaid) REFERENCES blog_media (mediaid) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_BA5AE01D90F9BA77 ON blog_post (thumbnail_mediaid)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE blog_post DROP FOREIGN KEY FK_BA5AE01D90F9BA77');
        $this->addSql('DROP INDEX IDX_BA5AE01D90F9BA77 ON blog_post');
        $this->addSql("ALTER TABLE blog_post DROP thumbnail_mediaid, CHANGE thumbnail_file_name thumbnail_file_name VARCHAR(255) NOT NULL COMMENT 'Thumbnail file name'");
        $this->addSql('DROP TABLE blog_media');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
