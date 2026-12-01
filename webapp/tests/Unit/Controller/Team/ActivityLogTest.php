<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Team;

use App\Entity\AuditLog;
use App\Entity\Problem;
use App\Tests\Unit\BaseTestCase;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a team looks at and downloads ends up in the audit log (#140).
 */
class ActivityLogTest extends BaseTestCase
{
    protected array $roles = ['team'];

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    /** The problem's ID, with its first test case made a sample so it has samples to download. */
    private function problemId(string $externalId): int
    {
        $problem = $this->em->getRepository(Problem::class)->findOneBy(['externalid' => $externalId]);
        $problem->getTestcases()->first()->setSample(true);
        $this->em->flush();
        return $problem->getProbid();
    }

    /** @return AuditLog[] */
    private function entries(string $action): array
    {
        $this->em->clear();
        return $this->em->getRepository(AuditLog::class)->findBy(['action' => $action], ['logid' => 'ASC']);
    }

    public function testSampleDownloadsAreLoggedOncePerFewMinutes(): void
    {
        $probId = $this->problemId('hello');
        $this->logIn();

        $this->client->request('GET', "/team/{$probId}/samples.zip");
        self::assertResponseIsSuccessful();
        $this->client->request('GET', "/team/{$probId}/samples.zip");
        self::assertResponseIsSuccessful();

        $entries = $this->entries('downloaded samples');
        self::assertCount(1, $entries);
        self::assertSame('problem', $entries[0]->getDatatype());
        self::assertSame((string)$probId, $entries[0]->getDataid());
        self::assertNotNull($entries[0]->getUser());
        self::assertNotNull($entries[0]->getCid());
    }

    public function testAnOlderEntryDoesNotHideANewDownload(): void
    {
        $probId = $this->problemId('hello');
        $this->logIn();
        $this->client->request('GET', "/team/{$probId}/samples.zip");

        // Move the first download ten minutes into the past.
        $this->em->createQuery('UPDATE ' . AuditLog::class . ' a SET a.logtime = :old WHERE a.action = :action')
            ->setParameter('old', Utils::now() - 600)
            ->setParameter('action', 'downloaded samples')
            ->execute();

        $this->client->request('GET', "/team/{$probId}/samples.zip");
        self::assertCount(2, $this->entries('downloaded samples'));
    }

    public function testOpeningTheEditorIsLoggedWithTheLanguage(): void
    {
        $probId = $this->problemId('hello');
        $this->logIn();

        // The fork first redirects to put the contest in the URL and its cookie; follow that,
        // as EditorControllerTest does. Only here: the other requests are not redirected.
        $this->client->followRedirects();
        $this->client->request('GET', "/team/editor/{$probId}/c");
        $this->client->followRedirects(false);
        self::assertResponseIsSuccessful();

        $entries = $this->entries('opened editor');
        self::assertCount(1, $entries);
        self::assertSame((string)$probId, $entries[0]->getDataid());
        self::assertSame('c', $entries[0]->getExtrainfo());
    }

    public function testNothingIsLoggedForAProblemThatIsNotAvailable(): void
    {
        $this->logIn();
        $this->client->request('GET', '/team/999999/samples.zip');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $this->entries('downloaded samples'));
    }
}
