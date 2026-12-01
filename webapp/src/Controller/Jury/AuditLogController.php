<?php declare(strict_types=1);

namespace App\Controller\Jury;

use App\Entity\AuditLog;
use App\Entity\Contest;
use App\Entity\Testcase;
use App\Entity\User;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Utils\Utils;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Exception;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route(path: '/jury/auditlog')]
class AuditLogController extends AbstractController
{
    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        protected readonly EventLogService $eventLogService
    ) {}

    #[Route(path: '', name: 'jury_auditlog')]
    public function indexAction(
        Request $request,
        #[MapQueryParameter]
        bool $showAll = false,
        #[MapQueryParameter]
        int $page = 1,
    ): Response {
        $timeFormat = (string)$this->config->get('time_format');

        $limit = 1000;

        $filters = $this->getFilters($request);

        $em = $this->em;
        $query = $em->createQueryBuilder()
                    ->select('a')
                    ->from(AuditLog::class, 'a')
                    ->orderBy('a.logid', 'DESC');
        $this->applyFilters($query, $filters);

        $paginator = new Paginator($query);
        if (!$showAll) {
            $paginator->getQuery()
                      ->setFirstResult($limit * ($page - 1))
                      ->setMaxResults($limit);
        }
        $auditlog_table= [];
        foreach ($paginator as $logline) {
            $data = [];
            $data['id']['value'] = $logline->getLogId();

            $time = $logline->getLogTime();
            $data['when']['value'] = Utils::printtime($time, $timeFormat);
            $data['when']['title'] = Utils::printtime($time, "Y-m-d H:i:s (T)");
            $data['when']['sortvalue'] = $time;

            $data['who']['value'] = $logline->getUser();
            if ($logline->getUser() !== null) {
                // Clicking a user shows everything that user did.
                $data['who']['link'] = $this->generateUrl('jury_auditlog', ['user' => $logline->getUser()]);
            }

            $datatype = $logline->getDatatype();
            $dataid = $logline->getDataId();
            $data['what']['value'] = $datatype . " " . $dataid . " " .
                            $logline->getAction() . " " .
                            $logline->getExtraInfo();
            if (!is_null($dataid)) {
                $dataurl = $this->generateDatatypeUrl($datatype, $dataid);
            } else {
                $dataurl = null;
            }
            if (isset($dataurl)) {
                $data['what']['link'] = $dataurl;
            }

            $cid = $logline->getCid();
            if ($cid) {
                    $data['where']['value'] = "c" . $cid;
                    $data['where']['sortvalue'] = $cid;
                    $data['where']['link'] = $this->generateUrl('jury_contest', ['contestId' => $cid]);
            } else {
                    $data['where']['value'] = '';
            }

            $auditlog_table[] = [ 'data' => $data, 'actions' => [] ];
        }
        $table_fields = [
            'id' => ['title' => 'ID', 'sort' => false],
            'when' => ['title' => 'time', 'sort' => false],
            'who' => ['title' => 'user', 'sort' => false],
            'where' => ['title' => 'contest', 'sort' => false],
            'what' => ['title' => 'action', 'sort' => false],
        ];

        $total = $paginator->count();
        $maxPages = ceil($total / $limit);
        $thisPage = $page;

        return $this->render('jury/auditlog.html.twig', [
            'auditlog' => $auditlog_table,
            'table_fields' => $table_fields,
            'table_options' => ['ordering' => 'false', 'searching' => 'false', 'full_clickable' => false],
            'maxPages' => $maxPages,
            'thisPage' => $thisPage,
            'showAll' => $showAll,
            'total' => $total,
            'filters' => $filters,
            'hasFilters' => (bool)array_filter($filters, fn($value) => $value !== null),
            'filterOptions' => $this->getFilterOptions(),
        ]);
    }

    /**
     * The filters from the query string (#153). Each is null when not set.
     *
     * @return array{user: ?string, cid: ?int, datatype: ?string, dataid: ?string, action: ?string,
     *               text: ?string, from: ?string, to: ?string}
     */
    private function getFilters(Request $request): array
    {
        $string = function (string $name) use ($request): ?string {
            $value = trim((string)$request->query->get($name, ''));
            return $value === '' ? null : $value;
        };
        $cid = $string('cid');
        return [
            'user'     => $string('user'),
            'cid'      => $cid !== null && ctype_digit($cid) ? (int)$cid : null,
            'datatype' => $string('datatype'),
            'dataid'   => $string('dataid'),
            'action'   => $string('action'),
            'text'     => $string('text'),
            'from'     => $this->validDateTime($string('from')),
            'to'       => $this->validDateTime($string('to')),
        ];
    }

    private function validDateTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            new DateTime($value);
            return $value;
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param array{user: ?string, cid: ?int, datatype: ?string, dataid: ?string, action: ?string,
     *              text: ?string, from: ?string, to: ?string} $filters
     */
    private function applyFilters(QueryBuilder $query, array $filters): void
    {
        foreach (['user', 'cid', 'datatype', 'dataid', 'action'] as $field) {
            if ($filters[$field] !== null) {
                $query->andWhere("a.$field = :$field")->setParameter($field, $filters[$field]);
            }
        }
        if ($filters['text'] !== null) {
            $query->andWhere('(a.extrainfo LIKE :text OR a.action LIKE :text OR a.dataid LIKE :text)')
                  ->setParameter('text', '%' . addcslashes($filters['text'], '%_\\') . '%');
        }
        if ($filters['from'] !== null) {
            $query->andWhere('a.logtime >= :from')
                  ->setParameter('from', (new DateTime($filters['from']))->getTimestamp());
        }
        if ($filters['to'] !== null) {
            $query->andWhere('a.logtime <= :to')
                  ->setParameter('to', (new DateTime($filters['to']))->getTimestamp());
        }
    }

    /**
     * The values to choose from: what actually occurs in the log.
     *
     * @return array{users: string[], datatypes: string[], actions: string[], contests: array<int, string>}
     */
    private function getFilterOptions(): array
    {
        $distinct = fn(string $field) => array_column($this->em->createQueryBuilder()
            ->select("DISTINCT a.$field AS value")
            ->from(AuditLog::class, 'a')
            ->andWhere("a.$field IS NOT NULL")
            ->orderBy('value')
            ->getQuery()
            ->getScalarResult(), 'value');

        $contests = [];
        foreach ($this->em->getRepository(Contest::class)->findBy([], ['starttime' => 'DESC']) as $contest) {
            $contests[$contest->getCid()] = sprintf('c%d - %s', $contest->getCid(), $contest->getShortname());
        }

        return [
            'users'     => $distinct('user'),
            'datatypes' => $distinct('datatype'),
            'actions'   => $distinct('action'),
            'contests'  => $contests,
        ];
    }

    private function generateDatatypeUrl(string $type, int|string|null $id): ?string
    {
        switch ($type) {
            case 'balloon':
                return $this->generateUrl('jury_balloons');
            case 'clarification':
                return $this->generateUrl('jury_clarification', ['id' => $id]);
            case 'configuration':
                return $this->generateUrl('jury_config');
            case 'contest':
                return $this->generateUrl('jury_contest', ['contestId' => $id]);
            case 'executable':
                return $this->generateUrl('jury_executable', ['execId' => $id]);
            case 'internal_error':
                return $this->generateUrl('jury_internal_error', ['errorId' => $id]);
            case 'judgehost':
                if ($id) {
                    return $this->generateUrl('jury_judgehost', ['judgehostid' => $id]);
                }
                return $this->generateUrl('jury_judgehosts');
            case 'judgehosts':
                return $this->generateUrl('jury_judgehosts');
            case 'judging':
                return $this->generateUrl('jury_submission_by_judging', ['jid' => $id]);
            case 'external_judgement':
                return $this->generateUrl('jury_submission_by_external_judgement', ['externalJudgement' => $id]);
            case 'language':
                return $this->generateUrl('jury_language', ['langId' => $id]);
            case 'problem':
                return $this->generateUrl('jury_problem', ['probId' => $id]);
            case 'submission':
                return $this->generateUrl('jury_submission', ['submitId' => $id]);
            case 'team':
                return $this->generateUrl('jury_team', ['teamId' => $id]);
            case 'team_affiliation':
                return $this->generateUrl('jury_team_affiliation', ['affilId' => $id]);
            case 'team_category':
                return $this->generateUrl('jury_team_category', ['categoryId' => $id]);
            case 'user':
                // Pre 6.1, usernames were stored instead of numeric IDs.
                if (!is_numeric($id)) {
                    $user = $this->em->getRepository(User::class)->findOneBy(['username'=>$id]);
                    $id = $user->getUserId();
                }
                return $this->generateUrl('jury_user', ['userId' => $id]);
            case 'testcase':
                // For testcase audit logs, the ID is actually the problem ID
                return $this->generateUrl('jury_problem_testcases', ['probId' => $id]);
        }
        return null;
    }
}
