<?php declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * An image of the blog (a thumbnail or an image in a post), kept in the database rather than on disk,
 * so a database backup holds the whole blog. Identified, and deduplicated, by the SHA-256 of its content.
 */
#[ORM\Entity]
#[ORM\Table(
    name: 'blog_media',
    options: ['collation' => 'utf8mb4_unicode_ci', 'charset' => 'utf8mb4', 'comment' => 'Images of the blog'],
)]
#[ORM\UniqueConstraint(name: 'hash', columns: ['hash'])]
class BlogMedia
{
    final public const EXTENSIONS = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'mediaid', options: ['comment' => 'Blog media ID', 'unsigned' => true])]
    private int $mediaid;

    #[ORM\Column(length: 64, options: ['comment' => 'SHA-256 of the content', 'fixed' => true])]
    private string $hash;

    #[ORM\Column(name: 'mime_type', length: 32, options: ['comment' => 'Image type, e.g. image/webp'])]
    private string $mimeType;

    #[ORM\Column(type: 'blobtext', options: ['comment' => 'The image'])]
    private string $content;

    #[ORM\Column(type: 'datetime_immutable', options: ['comment' => 'When it was stored'])]
    private DateTimeImmutable $created;

    public function __construct(string $content, string $mimeType)
    {
        $this->content  = $content;
        $this->mimeType = $mimeType;
        $this->hash     = hash('sha256', $content);
        $this->created  = new DateTimeImmutable();
    }

    public function getMediaid(): int
    {
        return $this->mediaid;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getExtension(): string
    {
        return self::EXTENSIONS[$this->mimeType] ?? 'bin';
    }

    public function getContent(): string
    {
        return $this->content;
    }
}
