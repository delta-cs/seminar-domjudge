<?php declare(strict_types=1);

namespace App\Controller\Team;

use App\Controller\BaseController;
use App\Entity\Clarification;
use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\ProblemAttachment;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\ScoreboardService;
use App\Service\StatisticsService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_TEAM')]
#[IsGranted(
    new Expression('user.getTeam() !== null'),
    message: 'You do not have a team associated with your account.'
)]
#[Route(path: '/team')]
class ProblemController extends BaseController
{
    public function __construct(
        DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        protected readonly StatisticsService $stats,
        protected readonly EventLogService $eventLogService,
        protected readonly ScoreboardService $scoreboardService,
        EntityManagerInterface $em,
        KernelInterface $kernel,
    ) {
        parent::__construct($em, $eventLogService, $dj, $kernel);
    }

    /**
     * @throws NonUniqueResultException
     */
    #[Route(path: '/problems', name: 'team_problems')]
    public function problemsAction(): Response
    {
        $team = $this->dj->getUser()->getTeam();
        $teamId = $team->getTeamid();

        $data = $this->dj->getTwigDataForProblemsAction($this->stats, $teamId);
        if ($contest = $this->dj->getCurrentContest($team->getTeamid())) {
            $data['unreadClarifications'] = $team->getUnreadClarifications()->filter(
                fn(Clarification $c) => $c->getContest()->getCid() === $contest->getCid()
            );

            $data['teamScoreboard'] = $this->scoreboardService->getTeamScoreboard($contest, $team->getTeamid());
        }

        return $this->render('team/problems.html.twig', $data);
    }


    #[Route(path: '/problems/{probId<\d+>}/statement', name: 'team_problem_statement')]
    public function problemStatementAction(int $probId): StreamedResponse
    {
        return $this->getBinaryFile($probId, function (
            int $probId,
            Contest $contest,
            ContestProblem $contestProblem
        ) {
            $problem = $contestProblem->getProblem();

            try {
                $response = $problem->getProblemStatementStreamedResponse();
                $this->dj->auditlogActivity('problem', $probId, 'viewed statement', null, $contest->getCid());
                return $response;
            } catch (BadRequestHttpException $e) {
                $this->addFlash('danger', $e->getMessage());
                return $this->redirectToRoute('team_problems');
            }
        });
    }

    /**
     * @throws NonUniqueResultException
     */
    #[Route(path: '/{probId<\d+>}/attachment/{attachmentId<\d+>}', name: 'team_problem_attachment')]
    public function attachmentAction(int $probId, int $attachmentId): StreamedResponse
    {
        return $this->getBinaryFile($probId, function (
            int $probId,
            Contest $contest,
            ContestProblem $contestProblem
        ) use ($attachmentId) {
            $response = $this->dj->getAttachmentStreamedResponse($contestProblem, $attachmentId);
            $attachment = $this->em->getRepository(ProblemAttachment::class)->find($attachmentId);
            $this->dj->auditlogActivity('problem', $probId, 'downloaded attachment',
                $attachment?->getName(), $contest->getCid());
            return $response;
        });
    }

    #[Route(path: '/{probId<\d+>}/samples.zip', name: 'team_problem_sample_zip')]
    public function sampleZipAction(int $probId): StreamedResponse
    {
        return $this->getBinaryFile($probId, function (int $probId, Contest $contest, ContestProblem $contestProblem) {
            $response = $this->dj->getSamplesZipStreamedResponse($contestProblem);
            $this->dj->auditlogActivity('problem', $probId, 'downloaded samples', null, $contest->getCid());
            return $response;
        });
    }

    /**
     * Get a binary file for the given problem ID using the given callable.
     *
     * Shared code between testcases, problem text and attachments.
     */
    protected function getBinaryFile(int $probId, callable $response): StreamedResponse
    {
        $user    = $this->dj->getUser();
        $contest = $this->dj->getCurrentContest($user->getTeam()->getTeamid());
        if (!$contest || !$contest->getFreezeData()->started()) {
            throw new NotFoundHttpException(sprintf('Problem p%d not found or not available', $probId));
        }
        $contestProblem = $this->em->getRepository(ContestProblem::class)->find([
            'problem' => $probId,
            'contest' => $contest,
        ]);
        if (!$contestProblem || !$contestProblem->getAllowSubmit()) {
            throw new NotFoundHttpException(sprintf('Problem p%d not found or not available', $probId));
        }

        return $response($probId, $contest, $contestProblem);
    }
}
