<?php declare(strict_types=1);

namespace App\Controller\Team;

use App\Controller\BaseController;
use App\Entity\Judging;
use App\Entity\JudgingRun;
use App\Entity\Language;
use App\Entity\Problem;
use App\Entity\Submission;
use App\Entity\SubmissionSource;
use App\Entity\Testcase;
use App\Form\Type\SubmitProblemType;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\SubmissionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
class SubmissionController extends BaseController
{
    final public const NEVER_SHOW_COMPILE_OUTPUT = 0;
    final public const ONLY_SHOW_COMPILE_OUTPUT_ON_ERROR = 1;
    final public const ALWAYS_SHOW_COMPILE_OUTPUT = 2;

    // The show_testcase_hints setting (#142).
    final public const HINTS_NEVER = 0;
    final public const HINTS_ON_CLICK = 1;
    final public const HINTS_RIGHT_AWAY = 2;

    public function __construct(
        EntityManagerInterface $em,
        protected readonly SubmissionService $submissionService,
        protected readonly EventLogService $eventLogService,
        DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        protected readonly FormFactoryInterface $formFactory,
        KernelInterface $kernel,
    ) {
        parent::__construct($em, $eventLogService, $dj, $kernel);
    }

    #[Route(path: '/submit/{problem}', name: 'team_submit')]
    public function createAction(Request $request, ?Problem $problem = null): Response
    {
        $user    = $this->dj->getUser();
        $team    = $user->getTeam();
        $contest = $this->dj->getCurrentContest($user->getTeam()->getTeamid());
        $data = [];
        if ($problem !== null) {
            $data['problem'] = $problem;
        }
        $form    = $this->formFactory
            ->createBuilder(SubmitProblemType::class, $data)
            ->setAction($this->generateUrl('team_submit'))
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($contest === null) {
                $this->addFlash('danger', 'No active contest');
            } elseif (!$this->dj->checkrole('jury') && !$contest->getFreezeData()->started()) {
                $this->addFlash('danger', 'Contest has not yet started');
            } else {
                /** @var Problem $problem */
                $problem = $form->get('problem')->getData();
                /** @var Language $language */
                $language = $form->get('language')->getData();
                /** @var UploadedFile[]|UploadedFile $files */
                $files      = $form->get('code')->getData();
                if (!is_array($files)) {
                    $files = [$files];
                }
                $entryPoint = $form->get('entry_point')->getData() ?: null;
                $submission = $this->submissionService->submitSolution(
                    $team, $this->dj->getUser(), $problem->getProbid(), $contest, $language, $files, SubmissionSource::TEAM_PAGE, null,
                    null, $entryPoint, null, null, $message
                );

                if ($submission) {
                    $this->addFlash(
                        'success',
                        'Submission done! Watch for the verdict in the list below.'
                    );
                } else {
                    $this->addFlash('danger', $message);
                }
                return $this->redirectToRoute('team_index');
            }
        }

        $data = ['form' => $form->createView(), 'problem' => $problem];
        $data['validFilenameRegex'] = SubmissionService::FILENAME_REGEX;

        if ($request->isXmlHttpRequest()) {
            return $this->render('team/submit_modal.html.twig', $data);
        } else {
            return $this->render('team/submit.html.twig', $data);
        }
    }

    /**
     * @throws NonUniqueResultException
     */
    #[Route(path: '/submission/{submitId<\d+>}', name: 'team_submission')]
    public function viewAction(Request $request, int $submitId): Response
    {
        $verificationRequired = (bool)$this->config->get('verification_required');
        $showCompile          = $this->config->get('show_compile');
        $showSampleOutput     = $this->config->get('show_sample_output');
        $allowDownload        = (bool)$this->config->get('allow_team_submission_download');
        $showTooLateResult    = $this->config->get('show_too_late_result');
        $user                 = $this->dj->getUser();
        $team                 = $user->getTeam();
        $contest              = $this->dj->getCurrentContest($team->getTeamid());
        /** @var Judging|null $judging */
        $judging = $this->em->createQueryBuilder()
            ->from(Judging::class, 'j')
            ->join('j.submission', 's')
            ->join('s.contest_problem', 'cp')
            ->join('cp.problem', 'p')
            ->join('s.language', 'l')
            ->select('j', 's', 'cp', 'p', 'l')
            ->andWhere('j.submission = :submitId')
            ->andWhere('j.valid = 1')
            ->andWhere('s.team = :team')
            ->setParameter('submitId', $submitId)
            ->setParameter('team', $team)
            ->getQuery()
            ->getOneOrNullResult();

        // Update seen status when viewing submission.
        if ($judging && $judging->getSubmission()->getSubmittime() < $contest->getEndtime() &&
            (!$verificationRequired || $judging->getVerified())) {
            $judging->setSeen(true);
            $this->em->flush();
        }

        $runs = [];
        if ($showSampleOutput && $judging && $judging->getResult() !== 'compiler-error') {
            $outputDisplayLimit    = (int)$this->config->get('output_display_limit');
            $outputTruncateMessage = sprintf("\n[output display truncated after %d B]\n", $outputDisplayLimit);

            $queryBuilder = $this->em->createQueryBuilder()
                ->from(Testcase::class, 't')
                ->join('t.content', 'tc')
                ->leftJoin('t.judging_runs', 'jr', Join::WITH, 'jr.judging = :judging')
                ->leftJoin('jr.output', 'jro')
                ->select('t', 'jr', 'tc')
                ->andWhere('t.problem = :problem')
                ->andWhere('t.sample = 1')
                ->setParameter('judging', $judging)
                ->setParameter('problem', $judging->getSubmission()->getProblem())
                ->orderBy('t.ranknumber');

            if ($outputDisplayLimit < 0) {
                $queryBuilder
                    ->addSelect('tc.output AS output_reference')
                    ->addSelect('jro.output_run AS output_run')
                    ->addSelect('jro.output_diff AS output_diff')
                    ->addSelect('jro.output_error AS output_error')
                    ->addSelect('jro.output_system AS output_system')
                    ->addSelect('jro.team_message AS team_message');
            } else {
                $queryBuilder
                    ->addSelect('TRUNCATE(tc.output, :outputDisplayLimit, :outputTruncateMessage) AS output_reference')
                    ->addSelect('TRUNCATE(jro.output_run, :outputDisplayLimit, :outputTruncateMessage) AS output_run')
                    ->addSelect('TRUNCATE(jro.output_diff, :outputDisplayLimit, :outputTruncateMessage) AS output_diff')
                    ->addSelect('TRUNCATE(jro.output_error, :outputDisplayLimit, :outputTruncateMessage) AS output_error')
                    ->addSelect('TRUNCATE(jro.output_system, :outputDisplayLimit, :outputTruncateMessage) AS output_system')
                    ->addSelect('TRUNCATE(jro.team_message, :outputDisplayLimit, :outputTruncateMessage) AS team_message')
                    ->setParameter('outputDisplayLimit', $outputDisplayLimit)
                    ->setParameter('outputTruncateMessage', $outputTruncateMessage);
            }

            $runs = $queryBuilder
                ->getQuery()
                ->getResult();
        }

        $hiddenTests = null;
        $sampleTests = [];
        $hints       = [];
        $hintMode    = (int)$this->config->get('show_testcase_hints');
        if ($judging && $judging->getResult() !== null && $judging->getResult() !== 'compiler-error') {
            $hiddenTests = $this->hiddenTestSummary($judging);
            $sampleTests = $this->sampleTestResults($judging);
            if ($hintMode !== self::HINTS_NEVER) {
                $hints = $this->failedTestHints($judging, $hintMode === self::HINTS_RIGHT_AWAY);
            }
        }

        $actuallyShowCompile = $showCompile == self::ALWAYS_SHOW_COMPILE_OUTPUT
            || ($showCompile == self::ONLY_SHOW_COMPILE_OUTPUT_ON_ERROR && $judging->getResult() === 'compiler-error');

        $data = [
            'judging' => $judging,
            'verificationRequired' => $verificationRequired,
            'showCompile' => $actuallyShowCompile,
            'allowDownload' => $allowDownload,
            'showSampleOutput' => $showSampleOutput,
            'runs' => $runs,
            'hiddenTests' => $hiddenTests,
            'sampleTests' => $sampleTests,
            'hints' => $hints,
            'showTooLateResult' => $showTooLateResult,
            'thumbnailSize' => $this->config->get('thumbnail_size'),
        ];
        if ($actuallyShowCompile) {
            $data['size'] = 'xl';
        }

        if ($request->isXmlHttpRequest()) {
            return $this->render('team/submission_modal.html.twig', $data);
        } else {
            return $this->render('team/submission.html.twig', $data);
        }
    }

    /**
     * @throws NonUniqueResultException
     */
    #[Route(path: '/submission/{submitId<\d+>}/download', name: 'team_submission_download')]
    public function downloadAction(int $submitId): Response
    {
        $allowDownload = (bool)$this->config->get('allow_team_submission_download');
        if (!$allowDownload) {
            throw new NotFoundHttpException('Submission download not allowed');
        }

        $user = $this->dj->getUser();
        $team = $user->getTeam();
        /** @var Submission|null $submission */
        $submission = $this->em->createQueryBuilder()
            ->from(Submission::class, 's')
            ->join('s.files', 'f')
            ->select('s, f')
            ->andWhere('s.submitid = :submitId')
            ->andWhere('s.team = :team')
            ->setParameter('submitId', $submitId)
            ->setParameter('team', $team)
            ->getQuery()
            ->getOneOrNullResult();

        if ($submission === null) {
            throw new NotFoundHttpException(sprintf('Submission with ID \'%s\' not found',
                $submitId));
        }

        if ($this->submissionService->getSubmissionFileCount($submission) === 1) {
            return $this->submissionService->getSubmissionFileResponse($submission);
        }

        return $this->submissionService->getSubmissionZipResponse($submission);
    }

    /**
     * How the judging did on the tests teams cannot see (#186, #111). Only counts, no details:
     * teams kept seeing all sample tests green next to a wrong answer and asking what failed.
     *
     * @return array{total: int, passed: int, failed: int, notRun: int, samplesFailed: int}|null
     *         null when the problem has no hidden tests
     */
    private function hiddenTestSummary(Judging $judging): ?array
    {
        $total = (int)$this->em->createQueryBuilder()
            ->from(Testcase::class, 't')
            ->select('COUNT(t.testcaseid)')
            ->andWhere('t.problem = :problem')
            ->andWhere('t.sample = 0')
            ->andWhere('t.deleted = 0')
            ->setParameter('problem', $judging->getSubmission()->getProblem())
            ->getQuery()
            ->getSingleScalarResult();
        if ($total === 0) {
            return null;
        }

        $counts = $this->em->createQueryBuilder()
            ->from(JudgingRun::class, 'jr')
            ->join('jr.testcase', 't')
            ->select('t.sample AS sample',
                "SUM(CASE WHEN jr.runresult = 'correct' THEN 1 ELSE 0 END) AS passed",
                "SUM(CASE WHEN jr.runresult IS NOT NULL AND jr.runresult <> 'correct' THEN 1 ELSE 0 END) AS failed")
            ->andWhere('jr.judging = :judging')
            ->andWhere('t.deleted = 0')
            ->setParameter('judging', $judging)
            ->groupBy('t.sample')
            ->getQuery()
            ->getArrayResult();

        $summary = ['total' => $total, 'passed' => 0, 'failed' => 0, 'notRun' => 0, 'samplesFailed' => 0];
        foreach ($counts as $row) {
            if ($row['sample']) {
                $summary['samplesFailed'] = (int)$row['failed'];
            } else {
                $summary['passed'] = (int)$row['passed'];
                $summary['failed'] = (int)$row['failed'];
            }
        }
        // Lazy evaluation stops at the first failure, so later tests never run.
        $summary['notRun'] = max(0, $total - $summary['passed'] - $summary['failed']);

        return $summary;
    }

    /**
     * Reveal the hint of a testcase the submission failed (#142), for show_testcase_hints "on click".
     * The reveal is recorded in the audit log, so the jury sees who needed which hints.
     */
    #[Route(path: '/submission/{submitId<\d+>}/hint/{testcaseId<\d+>}', name: 'team_submission_hint', methods: ['POST'])]
    public function hintAction(int $submitId, int $testcaseId): JsonResponse
    {
        if ((int)$this->config->get('show_testcase_hints') === self::HINTS_NEVER) {
            throw new NotFoundHttpException('Hints are not available.');
        }
        $judging = $this->visibleJudging($submitId);
        if (!$judging || $judging->getResult() === null || $judging->getResult() === 'compiler-error') {
            throw new NotFoundHttpException('Submission not found for this team or not judged yet.');
        }
        foreach ($this->failedTestHints($judging, true) as $hint) {
            if ($hint['testcaseId'] === $testcaseId) {
                // Logged on the problem, which the audit log links to and filters by.
                $this->dj->auditlogActivity('problem', $judging->getSubmission()->getProblemId(), 'revealed hint',
                    sprintf('testcase %d, submission %d', $testcaseId, $submitId),
                    $judging->getSubmission()->getContest()->getCid());
                return new JsonResponse(['hint' => $hint['hint']]);
            }
        }
        throw new NotFoundHttpException('No hint for this testcase.');
    }

    /**
     * The judging of the team's submission, if the team may see its result: the same rules as the
     * submission page (valid judging, not hidden as too late, verified when that is required).
     */
    private function visibleJudging(int $submitId): ?Judging
    {
        $team    = $this->dj->getUser()->getTeam();
        $contest = $this->dj->getCurrentContest($team->getTeamid());
        /** @var Judging|null $judging */
        $judging = $this->em->createQueryBuilder()
            ->from(Judging::class, 'j')
            ->join('j.submission', 's')
            ->select('j', 's')
            ->andWhere('j.submission = :submitId')
            ->andWhere('j.valid = 1')
            ->andWhere('s.team = :team')
            ->setParameter('submitId', $submitId)
            ->setParameter('team', $team)
            ->getQuery()
            ->getOneOrNullResult();
        if (!$judging || !$contest) {
            return null;
        }
        if (!$this->config->get('show_too_late_result')
            && $judging->getSubmission()->getSubmittime() >= $contest->getEndtime()) {
            return null;
        }
        if ($this->config->get('verification_required') && !$judging->getVerified()) {
            return null;
        }
        return $judging;
    }

    /**
     * How the submission did on each sample test (#143), in order; result null = not run.
     *
     * @return array<array{result: ?string}>
     */
    private function sampleTestResults(Judging $judging): array
    {
        return $this->em->createQueryBuilder()
            ->from(Testcase::class, 't')
            ->leftJoin('t.judging_runs', 'jr', Join::WITH, 'jr.judging = :judging')
            ->select('jr.runresult AS result')
            ->andWhere('t.problem = :problem')
            ->andWhere('t.sample = 1')
            ->andWhere('t.deleted = 0')
            ->setParameter('judging', $judging)
            ->setParameter('problem', $judging->getSubmission()->getProblem())
            ->orderBy('t.ranknumber')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The testcases the submission failed that have a hint (#142), in order. Hidden testcases are
     * not numbered, as teams only get a summary of those; the hint text is only included when asked.
     *
     * @return array<array{testcaseId: int, sample: bool, sampleNumber: ?int, hint: ?string}>
     */
    private function failedTestHints(Judging $judging, bool $withText): array
    {
        $problem = $judging->getSubmission()->getProblem();
        $sampleIds = array_column($this->em->createQueryBuilder()
            ->from(Testcase::class, 't')
            ->select('t.testcaseid')
            ->andWhere('t.problem = :problem')
            ->andWhere('t.sample = 1')
            ->andWhere('t.deleted = 0')
            ->setParameter('problem', $problem)
            ->orderBy('t.ranknumber')
            ->getQuery()
            ->getArrayResult(), 'testcaseid');

        $rows = $this->em->createQueryBuilder()
            ->from(JudgingRun::class, 'jr')
            ->join('jr.testcase', 't')
            ->select('t.testcaseid', 't.sample', 't.hint')
            ->andWhere('jr.judging = :judging')
            ->andWhere('t.deleted = 0')
            ->andWhere('jr.runresult IS NOT NULL')
            ->andWhere("jr.runresult <> 'correct'")
            ->andWhere('t.hint IS NOT NULL')
            ->setParameter('judging', $judging)
            ->orderBy('t.ranknumber')
            ->getQuery()
            ->getArrayResult();

        return array_map(function (array $row) use ($sampleIds, $withText) {
            $position = array_search($row['testcaseid'], $sampleIds, true);
            return [
                'testcaseId'   => (int)$row['testcaseid'],
                'sample'       => (bool)$row['sample'],
                'sampleNumber' => $position === false ? null : $position + 1,
                'hint'         => $withText ? $row['hint'] : null,
            ];
        }, $rows);
    }
}
