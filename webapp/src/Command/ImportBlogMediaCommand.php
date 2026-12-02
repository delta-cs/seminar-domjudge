<?php declare(strict_types=1);

namespace App\Command;

use App\Entity\BlogMedia;
use App\Entity\BlogPost;
use App\Service\BlogMediaService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Moves the blog images from the media directory into the database (BlogMedia): the thumbnails, and
 * the images in the posts, whose URLs are rewritten. Running it again only does what is left.
 */
#[AsCommand(
    name: 'domjudge:blog:import-media',
    description: 'Import the blog images from the media directory into the database'
)]
class ImportBlogMediaCommand extends Command
{
    /** Image URLs in posts: the file, or the image cache's copy of it. */
    private const IMAGE_URL = '#^(?:https?://[^/]+)?(?:/[^?]*?)?/media/(?:cache/resolve/[^/]+/media/)?images/([^?]+)(?:\?.*)?$#';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BlogMediaService $blogMedia,
        #[Autowire(param: 'image_directory')]
        private readonly string $imageDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED,
                'The directory with the images (blog/thumbnails, blog/in-article)', $this->imageDirectory)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be imported');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $source = rtrim((string)$input->getOption('source'), '/');
        $dryRun = (bool)$input->getOption('dry-run');

        $imported = 0;
        $missing  = [];
        // The stored image, or null when the file is missing or a dry run only counts it.
        $import = function (string $relativePath) use ($source, $dryRun, &$imported, &$missing): ?BlogMedia {
            $file = $source . '/' . ltrim(rawurldecode($relativePath), '/');
            if (str_contains($relativePath, '..') || !is_file($file)) {
                $missing[] = $file;
                return null;
            }
            if ($dryRun) {
                $imported++;
                return null;
            }
            try {
                $media = $this->blogMedia->store((string)file_get_contents($file));
            } catch (InvalidArgumentException $e) {
                $missing[] = $file . ' (' . $e->getMessage() . ')';
                return null;
            }
            $imported++;
            return $media;
        };

        /** @var BlogPost[] $posts */
        $posts = $this->em->getRepository(BlogPost::class)->findAll();
        $changedPosts = 0;
        foreach ($posts as $post) {
            $changed = false;

            if ($post->getThumbnail() === null && $post->getThumbnailFileName()) {
                if ($media = $import($post->getThumbnailFileName())) {
                    $post->setThumbnail($media);
                    $post->setThumbnailFileName(null);
                }
                $changed = true;
            }

            try {
                $body = json_decode($post->getBody(), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $io->warning(sprintf('Post %d: the body is not EditorJS JSON, left as it is.', $post->getBlogpostid()));
                $body = null;
            }
            if (is_array($body) && is_array($body['blocks'] ?? null)) {
                $bodyChanged = false;
                foreach ($body['blocks'] as &$block) {
                    $url = $block['data']['file']['url'] ?? null;
                    if (($block['type'] ?? null) !== 'image' || !is_string($url)
                        || !preg_match(self::IMAGE_URL, $url, $match)) {
                        continue;
                    }
                    if ($media = $import($match[1])) {
                        $block['data']['file']['url'] = $this->blogMedia->url($media);
                        $bodyChanged = true;
                    }
                    $changed = true;
                }
                unset($block);
                if ($bodyChanged) {
                    $post->setBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                }
            }

            if ($changed) {
                $changedPosts++;
            }
        }
        if (!$dryRun) {
            $this->em->flush();
        }

        $io->text(sprintf('%s %d image(s) in %d post(s) of %d.',
            $dryRun ? 'Would import' : 'Imported', $imported, $changedPosts, count($posts)));
        if ($missing) {
            $io->error(array_merge(['These images were not found or are not images; their posts still point to the files:'], $missing));
            return Command::FAILURE;
        }
        $io->success($dryRun ? 'Nothing was changed (dry run).' : 'The blog images are in the database.');
        return Command::SUCCESS;
    }
}
