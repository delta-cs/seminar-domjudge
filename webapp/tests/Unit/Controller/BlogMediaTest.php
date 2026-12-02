<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Entity\BlogMedia;
use App\Entity\BlogPost;
use App\Service\BlogMediaService;
use App\Tests\Unit\BaseTestCase;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Blog images are kept in the database (BlogMedia) and served from there.
 */
class BlogMediaTest extends BaseTestCase
{
    protected array $roles = [];

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function service(): BlogMediaService
    {
        return static::getContainer()->get(BlogMediaService::class);
    }

    /** A PNG with some detail, so WebP comes out smaller. */
    private function png(int $seed = 1): string
    {
        $image = imagecreatetruecolor(64, 48);
        for ($x = 0; $x < 64; $x++) {
            imageline($image, $x, 0, $x, 47, imagecolorallocate($image, ($x * 4 + $seed) % 256, ($x * 2) % 256, $seed % 256));
        }
        ob_start();
        imagepng($image);
        return (string)ob_get_clean();
    }

    public function testAnImageIsStoredOnceAndServedWithLongCaching(): void
    {
        $media = $this->service()->store($this->png());
        self::assertSame($media->getMediaid(), $this->service()->store($this->png())->getMediaid());
        self::assertContains($media->getMimeType(), ['image/webp', 'image/png']);

        $url = $this->service()->url($media);
        self::assertMatchesRegularExpression('#^/blog/media/[0-9a-f]{64}\.(webp|png)$#', $url);

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame($media->getMimeType(), $response->headers->get('Content-Type'));
        self::assertSame($media->getContent(), $response->getContent());
        self::assertStringContainsString('public', (string)$response->headers->get('Cache-Control'));
        self::assertStringContainsString('immutable', (string)$response->headers->get('Cache-Control'));

        // A browser that has it gets "not modified".
        $this->client->request('GET', $url, server: ['HTTP_IF_NONE_MATCH' => '"' . $media->getHash() . '"']);
        self::assertResponseStatusCodeSame(304);

        // The wrong extension, or an unknown hash, is not found.
        $this->client->request('GET', '/blog/media/' . $media->getHash() . '.gif');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/blog/media/' . str_repeat('0', 64) . '.png');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyImagesAreAccepted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->store('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    }

    public function testTheEditorUploadsIntoTheDatabase(): void
    {
        $this->roles = ['admin'];
        $this->logIn();
        $file = tempnam(sys_get_temp_dir(), 'blog') . '.png';
        file_put_contents($file, $this->png(7));

        $this->client->request('POST', '/jury/blog/send/image-upload',
            files: ['image' => new UploadedFile($file, 'picture.png', 'image/png', null, true)]);
        self::assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame(1, $data['success']);
        self::assertMatchesRegularExpression('#^/blog/media/([0-9a-f]{64})\.(webp|png)$#', $data['file']['url']);

        preg_match('#/blog/media/([0-9a-f]{64})#', $data['file']['url'], $match);
        self::assertNotNull($this->em()->getRepository(BlogMedia::class)->findOneBy(['hash' => $match[1]]));
    }

    public function testExistingFilesAreImported(): void
    {
        $source = sys_get_temp_dir() . '/blog-import-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->dumpFile("$source/blog/thumbnails/thumb.png", $this->png(11));
        $fs->dumpFile("$source/blog/in-article/inside.png", $this->png(22));

        $post = new BlogPost();
        $post->setSlug('imported-post');
        $post->setTitle('Imported post');
        $post->setSubtitle('With images');
        $post->setPublishtime(new DateTime('-1 day'));
        $post->setThumbnailFileName('blog/thumbnails/thumb.png');
        $post->setBody(json_encode(['time' => 1, 'version' => '2.0', 'blocks' => [
            ['type' => 'paragraph', 'data' => ['text' => 'Before']],
            ['type' => 'image', 'data' => ['caption' => '', 'file' => [
                'url' => 'https://old.example.com/media/cache/resolve/cache/media/images/blog/in-article/inside.png',
            ]]],
        ]]));
        $this->em()->persist($post);
        $this->em()->flush();

        $application = new Application(static::$kernel);
        $tester = new CommandTester($application->find('domjudge:blog:import-media'));
        self::assertSame(Command::SUCCESS, $tester->execute(['--source' => $source]));
        self::assertStringContainsString('Imported 2 image(s)', $tester->getDisplay());

        $this->em()->clear();
        $post = $this->em()->getRepository(BlogPost::class)->findOneBy(['slug' => 'imported-post']);
        self::assertNotNull($post->getThumbnail());
        self::assertNull($post->getThumbnailFileName());
        $url = json_decode($post->getBody(), true)['blocks'][1]['data']['file']['url'];
        self::assertMatchesRegularExpression('#^/blog/media/[0-9a-f]{64}\.(webp|png)$#', $url);

        // Again: nothing left to do.
        self::assertSame(Command::SUCCESS, $tester->execute(['--source' => $source]));
        self::assertStringContainsString('Imported 0 image(s)', $tester->getDisplay());

        // A file that is not there is reported, and its post keeps pointing to it.
        $fs->remove("$source/blog/thumbnails/thumb.png");
        $post->setThumbnail(null);
        $post->setThumbnailFileName('blog/thumbnails/thumb.png');
        $this->em()->flush();
        self::assertSame(Command::FAILURE, $tester->execute(['--source' => $source]));
        $fs->remove($source);
    }
}
