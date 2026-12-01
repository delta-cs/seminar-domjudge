<?php declare(strict_types=1);

namespace App\Controller\Team;

use App\Controller\BaseController;
use App\DataTransferObject\SubmissionRestriction;
use App\Entity\Clarification;
use App\Entity\Language;
use App\Form\Type\PrintType;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\ScoreboardService;
use App\Service\SubmissionService;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use GuzzleHttp\Psr7\Uri;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_TEAM')]
#[IsGranted(
    new Expression('user.getTeam() !== null'),
    message: 'You do not have a team associated with your account.'
)]
#[Route(path: '/team')]
class MiscController extends BaseController
{
    public function __construct(
        DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        EntityManagerInterface $em,
        protected readonly ScoreboardService $scoreboardService,
        protected readonly SubmissionService $submissionService,
        protected readonly EventLogService $eventLogService,
        KernelInterface $kernel,
    ) {
        parent::__construct($em, $eventLogService, $dj, $kernel);
    }

    /**
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    #[Route(path: '', name: 'team_index')]
    public function homeAction(Request $request): Response
    {
        $user    = $this->dj->getUser();
        $team    = $user->getTeam();
        $teamId  = $team->getTeamid();
        $contest = $this->dj->getCurrentContest($teamId);

        $data = [
            'team' => $team,
            'contest' => $contest,
            'refresh' => [
                'after' => 30,
                'url' => $this->generateUrl('team_index'),
                'ajax' => true,
            ],
            'maxWidth' => $this->config->get('team_column_width'),
        ];
        if ($contest) {
            $this->checkForSendingWelcomeMessage($contest->getCid());

            $scoreboard = $this->scoreboardService
                ->getTeamScoreboard($contest, $teamId, false);
            $data = array_merge(
                $data,
                $this->scoreboardService->getScoreboardTwigData(
                    $request, null, '', true, false, false,
                    $contest, $scoreboard
                )
            );
            $data['limitToTeams'] = [$team];
            $data['verificationRequired'] = $this->config->get('verification_required');
            // We need to clear the entity manager, because loading the team scoreboard seems to break getting submission
            // contestproblems for the contest we get the scoreboard for.
            $this->em->clear();
            $data['submissions'] = $this->submissionService->getSubmissionList(
                [$contest->getCid() => $contest],
                new SubmissionRestriction(teamId: $teamId),
                paginated: false
            )[0];

            /** @var Clarification[] $clarifications */
            $clarifications = $this->em->createQueryBuilder()
                ->from(Clarification::class, 'c')
                ->leftJoin('c.problem', 'p')
                ->leftJoin('c.sender', 's')
                ->leftJoin('c.recipient', 'r')
                ->select('c', 'p')
                ->andWhere('c.contest = :contest')
                ->andWhere('c.sender IS NULL')
                ->andWhere('c.recipient = :team OR c.recipient IS NULL')
                ->setParameter('contest', $contest)
                ->setParameter('team', $team)
                ->addOrderBy('c.submittime', 'DESC')
                ->addOrderBy('c.clarid', 'DESC')
                ->getQuery()
                ->getResult();

            /** @var Clarification[] $clarificationRequests */
            $clarificationRequests = $this->em->createQueryBuilder()
                ->from(Clarification::class, 'c')
                ->leftJoin('c.problem', 'p')
                ->leftJoin('c.sender', 's')
                ->leftJoin('c.recipient', 'r')
                ->select('c', 'p')
                ->andWhere('c.contest = :contest')
                ->andWhere('c.sender = :team')
                ->setParameter('contest', $contest)
                ->setParameter('team', $team)
                ->addOrderBy('c.submittime', 'DESC')
                ->addOrderBy('c.clarid', 'DESC')
                ->getQuery()
                ->getResult();

            $data['clarifications']        = $clarifications;
            $data['clarificationRequests'] = $clarificationRequests;
            $data['unreadClarifications'] = $team->getUnreadClarifications()->filter(
                fn(Clarification $c) => $c->getContest()->getCid() === $contest->getCid()
            );
            $data['categories']            = $this->config->get('clar_categories');
            $data['allowDownload']         = (bool)$this->config->get('allow_team_submission_download');
            $data['showTooLateResult']     = $this->config->get('show_too_late_result');
        }

        if ($request->isXmlHttpRequest()) {
            $data['ajax'] = true;
            return $this->render('team/partials/index_content.html.twig', $data);
        }

        return $this->render('team/index.html.twig', $data);
    }

    #[Route(path: '/updates', methods: ['GET'], name: 'team_ajax_updates')]
    public function updatesAction(): JsonResponse
    {
        return $this->json(['unread_clarifications' => $this->dj->getUnreadClarifications()]);
    }

    #[Route(path: '/change-contest/{contestId<-?\d+>}', name: 'team_change_contest')]
    public function changeContestAction(Request $request, RouterInterface $router, int $contestId): Response
    {
        if ($contestId != -1) {
            $this->checkForSendingWelcomeMessage($contestId);
        }

        if ($this->isLocalReferer($router, $request)) {
            $uri = new Uri($request->headers->get('referer'));
            $response = new RedirectResponse((string)$uri->withQuery(''));
            // A page about one clarification, submission or problem belongs to the contest
            // we are leaving, so going back to it would show a 404 (#26). Go to the list instead.
            if ($fallback = $this->contestNeutralRoute($router, $request, $uri->getPath())) {
                $response = $this->redirectToRoute($fallback);
            }
        } else {
            $response = $this->redirectToRoute('team_index');
        }
        return $this->dj->setCookie('domjudge_cid', (string)$contestId, 0, null, '', false, false,
                                                 $response);
    }

    /**
     * The overview to go to instead of a contest-specific page, or null to stay on the page.
     */
    private function contestNeutralRoute(RouterInterface $router, Request $request, string $refererPath): ?string
    {
        $path = substr($refererPath, strlen($request->getBasePath()));
        $context = $router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');
        try {
            $parameters = $router->match($path);
        } catch (ExceptionInterface) {
            return null;
        } finally {
            $context->setMethod($method);
        }

        if (!str_starts_with($parameters['_route'] ?? '', 'team_')) {
            return null;
        }
        $ids = array_diff(array_keys($parameters), ['_route', '_controller', 'teamId']);
        $ids = array_filter($ids, fn(string $name) => !str_starts_with($name, '_'));
        if (!$ids) {
            return null;
        }
        if (array_intersect($ids, ['probId', 'problem'])) {
            return 'team_problems';
        }
        return 'team_index';
    }

    #[Route(path: '/print', name: 'team_print')]
    public function printAction(Request $request): Response
    {
        if (!$this->config->get('print_command')) {
            throw new AccessDeniedHttpException("Printing disabled in config");
        }

        $form = $this->createForm(PrintType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            /** @var UploadedFile $file */
            $file             = $data['code'];
            $realfile         = $file->getRealPath();
            $originalfilename = $file->getClientOriginalName();

            $langid = $data['langid'];
            $ret = $this->dj->printUserFile(
                $realfile,
                $originalfilename,
                $langid,
                true
            );

            return $this->render('team/print_result.html.twig', [
                'success' => $ret[0],
                'output' => $ret[1],
            ]);
        }

        return $this->render('team/print.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route(path: '/docs', name: 'team_docs')]
    public function docsAction(): Response
    {
        return $this->render('team/docs.html.twig');
    }

    #[Route(path: '/problemset', name: 'team_contest_problemset')]
    public function contestProblemsetAction(): StreamedResponse
    {
        $user    = $this->dj->getUser();
        $contest = $this->dj->getCurrentContest($user->getTeam()->getTeamid());
        if (!$contest->getFreezeData()->started()) {
            throw new NotFoundHttpException('Contest text not found or not available');
        }
        $response = $contest->getContestProblemsetStreamedResponse();
        $this->dj->auditlogActivity('contest', $contest->getCid(), 'downloaded problem set', null, $contest->getCid());
        return $response;
    }

    private function checkForSendingWelcomeMessage(int $contestId): void
    {
        $team = $this->dj->getUser()->getTeam();
        $contest = $this->dj->getContest($contestId);

        if ($team->getReceivedClarifications()->exists(
            fn(int $key, Clarification $c) => $c->getContest()->getCid() === $contestId
        )) {
            return;
        }

        $clarification = new Clarification();

        $clarification->setContest($contest);

        // to be changed
        $clarification->setRecipient($team);
        $clarification->setAnswered(true);
        $clarification->setBody($this->config->get('welcome_message_body'));
        $clarification->setSubmittime(Utils::now());

        $team->addUnreadClarification($clarification);

        $this->em->persist($clarification);
        $this->em->flush();

        $clarId = $clarification->getClarId();
        $this->dj->auditlog('clarification', $clarId, 'added', null, null, $contest->getCid());
        $this->eventLogService->log('clarification', $clarId, 'create', $contest->getCid());
    }
}
