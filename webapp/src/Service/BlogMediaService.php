<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\BlogMedia;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Stores blog images in the database (BlogMedia) and gives their URLs.
 */
class BlogMediaService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    /**
     * Store an image; the same image twice is stored once. PNG and JPEG become WebP when that is
     * smaller (as the image cache used to serve them). Throws InvalidArgumentException if it is not
     * a PNG, JPEG, GIF or WebP image.
     */
    public function store(string $content): BlogMedia
    {
        $info = @getimagesizefromstring($content);
        $mimeType = $info['mime'] ?? null;
        if (!isset(BlogMedia::EXTENSIONS[$mimeType])) {
            throw new InvalidArgumentException('Only PNG, JPEG, GIF and WebP images can be uploaded.');
        }

        if (in_array($mimeType, ['image/png', 'image/jpeg'], true) && function_exists('imagewebp')) {
            $webp = $this->toWebp($content);
            if ($webp !== null && strlen($webp) < strlen($content)) {
                [$content, $mimeType] = [$webp, 'image/webp'];
            }
        }

        $existing = $this->em->getRepository(BlogMedia::class)->findOneBy(['hash' => hash('sha256', $content)]);
        if ($existing) {
            return $existing;
        }
        $media = new BlogMedia($content, $mimeType);
        $this->em->persist($media);
        $this->em->flush();
        return $media;
    }

    public function url(BlogMedia $media): string
    {
        return $this->urlGenerator->generate('blog_media', [
            'hash' => $media->getHash(),
            'extension' => $media->getExtension(),
        ]);
    }

    private function toWebp(string $content): ?string
    {
        $image = @imagecreatefromstring($content);
        if ($image === false) {
            return null;
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        $ok = imagewebp($image, null, 85);
        $webp = ob_get_clean();
        return $ok && is_string($webp) && $webp !== '' ? $webp : null;
    }
}
