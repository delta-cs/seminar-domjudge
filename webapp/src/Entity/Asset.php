<?php declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * An uploaded logo of an affiliation, team photo or contest banner. DOMjudge serves these from files
 * in webapp/public/images/; the database keeps them too, so they are in its backups and come back
 * into a new container (bin/console domjudge:assets:restore, run at every start).
 */
#[ORM\Entity]
#[ORM\Table(
    name: 'asset',
    options: ['collation' => 'utf8mb4_unicode_ci', 'charset' => 'utf8mb4', 'comment' => 'Uploaded logos, team photos and contest banners'],
)]
#[ORM\UniqueConstraint(name: 'type_externalid', columns: ['type', 'externalid'])]
class Asset
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'assetid', options: ['comment' => 'Asset ID', 'unsigned' => true])]
    private int $assetid;

    #[ORM\Column(length: 32, options: ['comment' => 'affiliation, team or contest'])]
    private string $type;

    #[ORM\Column(length: 255, options: ['comment' => 'External ID of the affiliation, team or contest'])]
    private string $externalid;

    #[ORM\Column(length: 4, options: ['comment' => 'File extension: png, jpg or svg'])]
    private string $extension;

    #[ORM\Column(type: 'blobtext', options: ['comment' => 'The image'])]
    private string $content;

    #[ORM\Column(type: 'datetime_immutable', options: ['comment' => 'When it was uploaded'])]
    private DateTimeImmutable $updated;

    public function __construct(string $type, string $externalid)
    {
        $this->type       = $type;
        $this->externalid = $externalid;
    }

    public function setImage(string $extension, string $content): self
    {
        $this->extension = $extension;
        $this->content   = $content;
        $this->updated   = new DateTimeImmutable();
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getExternalid(): string
    {
        return $this->externalid;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function getContent(): string
    {
        return $this->content;
    }
}
