<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\BlogMedia;
use App\Entity\BlogPost;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Setono\EditorJS\Parser\BlockParser\CodeBlockParser;
use Setono\EditorJS\Parser\BlockParser\HeaderBlockParser;
use Setono\EditorJS\Parser\BlockParser\ImageBlockParser;
use Setono\EditorJS\Parser\BlockParser\ListBlockParser;
use Setono\EditorJS\Parser\BlockParser\ParagraphBlockParser;
use Setono\EditorJS\Parser\BlockParser\TableBlockParser;
use Setono\EditorJS\Parser\Parser;
use Setono\EditorJS\Renderer\BlockRenderer\CodeBlockRenderer;
use Setono\EditorJS\Renderer\BlockRenderer\HeaderBlockRenderer;
use Setono\EditorJS\Renderer\BlockRenderer\ImageBlockRenderer;
use Setono\EditorJS\Renderer\BlockRenderer\ListBlockRenderer;
use Setono\EditorJS\Renderer\BlockRenderer\ParagraphBlockRenderer;
use Setono\EditorJS\Renderer\BlockRenderer\TableBlockRenderer;
use Setono\EditorJS\Renderer\Renderer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;


#[Route("/blog")]
class BlogController extends BaseController
{
    private int $postsPerPage;

    public function __construct(
        EntityManagerInterface $em,
        DOMJudgeService $dj,
        KernelInterface $kernel,
        EventLogService $eventLogService,
        protected readonly ConfigurationService $config,
        protected readonly Security $security,
    ) {
        parent::__construct($em, $eventLogService, $dj, $kernel);
        $this->postsPerPage = $this->config->get('blog_posts_per_page');
    }

    #[Route("", name: "blog_list")]
    public function listAction(Request $request): Response
    {
        $totalPosts = $this->em->getRepository(BlogPost::class)
            ->createQueryBuilder('bp')
            ->select('count(bp.blogpostid)')
            ->where('bp.publishtime <= :now')
            ->getQuery()
            ->setParameter('now', new DateTime())
            ->getSingleScalarResult();

        $totalPages = ceil($totalPosts / $this->postsPerPage);

        $page = (int)min($request->query->getInt('page', 1), $totalPages);
        $page = (int)max($page, 1);

        $blogPosts = $this->em->getRepository(BlogPost::class)
            ->createQueryBuilder('bp')
            ->orderBy('bp.publishtime', 'DESC')
            ->where('bp.publishtime <= :now')
            ->setFirstResult(($page - 1) * $this->postsPerPage)
            ->setMaxResults($this->postsPerPage)
            ->getQuery()
            ->setParameter('now', new DateTime())
            ->getResult();

        return $this->render('blog/blog_list.html.twig', [
            'posts' => $blogPosts,
            'page' => $page,
            'totalPages' => $totalPages,
        ]);
    }

    /**
     * A blog image from the database. The address names the content's hash, so it never changes:
     * browsers and proxies may keep it for a year.
     */
    #[Route('/media/{hash}.{extension}', name: 'blog_media',
        requirements: ['hash' => '[0-9a-f]{64}', 'extension' => 'png|jpg|gif|webp'], methods: ['GET', 'HEAD'])]
    public function mediaAction(Request $request, string $hash, string $extension): Response
    {
        /** @var BlogMedia|null $media */
        $media = $this->em->getRepository(BlogMedia::class)->findOneBy(['hash' => $hash]);
        if (!$media || $media->getExtension() !== $extension) {
            throw new NotFoundHttpException('No such image.');
        }

        $response = new Response();
        // The same for everyone: do not let a logged-in visitor's session make it private.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->setEtag($hash);
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->setImmutable();
        if ($response->isNotModified($request)) {
            return $response;
        }
        $response->setContent($media->getContent());
        $response->headers->set('Content-Type', $media->getMimeType());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    #[Route("/{slug}", name: "blog_post")]
    public function viewAction(string $slug): Response
    {
        /** @var BlogPost|null $blogPost */
        $blogPost = $this->em->getRepository(BlogPost::class)->findOneBy(['slug' => $slug]);

        if (!$blogPost || !$blogPost->isPublished()) {
            throw new NotFoundHttpException(sprintf('Blog post with slug %s not found', $slug));
        }

        $parser = new Parser();
        $parser->addBlockParser(new ParagraphBlockParser());
        $parser->addBlockParser(new HeaderBlockParser());
        $parser->addBlockParser(new ListBlockParser());
        $parser->addBlockParser(new ImageBlockParser());
        $parser->addBlockParser(new CodeBlockParser());
        $parser->addBlockParser(new TableBlockParser());
        $parserResult = $parser->parse($blogPost->getBody());

        $renderer = new Renderer();
        $renderer->addBlockRenderer(new ParagraphBlockRenderer());
        $renderer->addBlockRenderer(new HeaderBlockRenderer());
        $renderer->addBlockRenderer(new ListBlockRenderer());
        $renderer->addBlockRenderer(new ImageBlockRenderer());
        $renderer->addBlockRenderer(new CodeBlockRenderer());
        $renderer->addBlockRenderer(new TableBlockRenderer());

        $body = $renderer->render($parserResult);

        $blogPostData = [
            'title' => $blogPost->getTitle(),
            'subtitle' => $blogPost->getSubtitle(),
            'author' => $blogPost->getAuthor(),
            'body' => $body,
            'publishTime' => $blogPost->getPublishtime(),
        ];

        return $this->render('blog/blog_post.html.twig',
            $blogPostData
        );
    }
}
