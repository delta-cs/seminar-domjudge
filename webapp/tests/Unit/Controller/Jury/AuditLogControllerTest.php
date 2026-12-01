<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Jury;

use App\Entity\AuditLog;
use App\Entity\Contest;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Filtering the audit log (#153).
 */
class AuditLogControllerTest extends BaseTestCase
{
    protected array $roles = ['admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        // Start from a known log: only the entries below.
        $em->createQuery('DELETE FROM ' . AuditLog::class)->execute();
        $cid = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo'])->getCid();

        $entries = [
            // logtime, cid, user, datatype, dataid, action, extrainfo
            [strtotime('2026-01-10 10:00:00'), $cid, 'alice', 'submission', '11', 'added', 'from shell'],
            [strtotime('2026-01-10 11:00:00'), $cid, 'bob', 'submission', '12', 'added', null],
            [strtotime('2026-01-11 09:00:00'), null, 'alice', 'problem', '3', 'updated', 'changed timelimit'],
            [strtotime('2026-01-12 09:00:00'), null, null, 'judgehost', 'judgehost-1', 'registered', null],
        ];
        foreach ($entries as [$time, $entryCid, $user, $datatype, $dataid, $action, $extrainfo]) {
            $em->persist((new AuditLog())
                ->setLogtime($time)
                ->setCid($entryCid)
                ->setUser($user)
                ->setDatatype($datatype)
                ->setDataid($dataid)
                ->setAction($action)
                ->setExtrainfo($extrainfo));
        }
        $em->flush();
    }

    /**
     * @param array<string, string> $query
     * @return string[] the "action" column of the rows shown
     */
    private function rowsFor(array $query): array
    {
        $this->verifyPageResponse('GET', '/jury/auditlog?' . http_build_query($query), 200);
        return $this->getCurrentCrawler()->filter('table tbody tr')->each(
            fn($row) => trim(preg_replace('/\s+/', ' ', $row->filter('td')->last()->text()))
        );
    }

    public function testWithoutFiltersEverythingIsShown(): void
    {
        self::assertCount(4, $this->rowsFor([]));
        self::assertSelectorTextContains('p.text-muted', '4 entries.');
    }

    public function testFilterByUser(): void
    {
        self::assertSame(
            ['problem 3 updated changed timelimit', 'submission 11 added from shell'],
            $this->rowsFor(['user' => 'alice'])
        );
        self::assertSelectorTextContains('p.text-muted', '2 entries match the filters.');
    }

    public function testFilterByTypeAndAction(): void
    {
        self::assertSame(['submission 12 added', 'submission 11 added from shell'],
            $this->rowsFor(['datatype' => 'submission', 'action' => 'added']));
        self::assertSame(['submission 12 added'], $this->rowsFor(['datatype' => 'submission', 'dataid' => '12']));
    }

    public function testFilterByContest(): void
    {
        $cid = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Contest::class)->findOneBy(['shortname' => 'demo'])->getCid();
        self::assertCount(2, $this->rowsFor(['cid' => (string)$cid]));
    }

    public function testFilterByText(): void
    {
        self::assertSame(['problem 3 updated changed timelimit'], $this->rowsFor(['text' => 'timelimit']));
        // LIKE wildcards are taken literally.
        self::assertSame([], $this->rowsFor(['text' => '%']));
    }

    public function testFilterByTime(): void
    {
        self::assertSame(
            ['problem 3 updated changed timelimit', 'submission 12 added'],
            $this->rowsFor(['from' => '2026-01-10T10:30', 'to' => '2026-01-11T12:00'])
        );
        // An unparsable time is ignored rather than failing the page.
        self::assertCount(4, $this->rowsFor(['from' => 'not a date']));
    }

    public function testUserLinksToTheirFilteredLog(): void
    {
        $this->rowsFor([]);
        self::assertSelectorExists('table a[href="/jury/auditlog?user=bob"]');
    }

    public function testFilterOptionsComeFromTheLog(): void
    {
        $this->rowsFor([]);
        $crawler = $this->getCurrentCrawler();
        self::assertSame(['', 'judgehost', 'problem', 'submission'],
            $crawler->filter('#filter-datatype option')->extract(['value']));
        self::assertSame(['alice', 'bob'], $crawler->filter('#filter-user-options option')->extract(['value']));
    }
}
