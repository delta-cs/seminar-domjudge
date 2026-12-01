<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Team;

use App\Entity\AuditLog;
use App\Entity\Problem;
use App\Entity\Testcase;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hints of the testcases a submission failed (#142), and the sample tests one by one (#143).
 * The demo problem fltcmp has one sample test and three hidden ones.
 */
class SubmissionTestcaseHintsTest extends BaseTestCase
{
    use JudgedSubmissionTrait;

    protected array $roles = ['team'];

    private EntityManagerInterface $em;

    /** @var Testcase[] fltcmp's testcases: the sample, then the three hidden ones */
    private array $testcases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $problem = $this->em->getRepository(Problem::class)->findOneBy(['externalid' => 'fltcmp']);
        $this->testcases = $this->em->getRepository(Testcase::class)
            ->findBy(['problem' => $problem], ['ranknumber' => 'ASC']);
        $this->testcases[0]->setHint('Read the sample statement again.');
        $this->testcases[2]->setHint('What about negative numbers?');
        $this->testcases[3]->setHint('Very large input.');
        $this->em->flush();
    }

    /** Fails the sample and the second hidden test; the third hidden test (with a hint) passes. */
    private function submission(): int
    {
        return $this->judgedSubmission('wrong-answer', ['wrong-answer', 'correct', 'wrong-answer', 'correct']);
    }

    public function testHintsAreRevealedOnClickByDefault(): void
    {
        $submitId = $this->submission();
        $this->logIn();

        $crawler = $this->client->request('GET', "/team/submission/{$submitId}");
        static::assertResponseIsSuccessful();

        // Only the failed tests with a hint, and their text is not in the page yet.
        static::assertSelectorTextContains('#testcaseHints', 'Sample test 1:');
        static::assertSelectorTextContains('#testcaseHints', 'A hidden test:');
        static::assertCount(2, $crawler->filter('#testcaseHints [data-hint-url]'));
        $html = $this->client->getResponse()->getContent();
        static::assertStringNotContainsString('What about negative numbers?', $html);
        static::assertStringNotContainsString('Very large input.', $html);

        $hiddenId = $this->testcases[2]->getTestcaseid();
        $this->client->request('POST', "/team/submission/{$submitId}/hint/{$hiddenId}");
        static::assertResponseIsSuccessful();
        static::assertSame(['hint' => 'What about negative numbers?'],
            json_decode($this->client->getResponse()->getContent(), true));

        // The jury sees who needed which hint.
        $this->em->clear();
        $logged = $this->em->getRepository(AuditLog::class)->findBy(['action' => 'revealed hint']);
        static::assertCount(1, $logged);
        static::assertSame('problem', $logged[0]->getDatatype());
        static::assertSame((string)$this->testcases[2]->getProblem()->getProbid(), $logged[0]->getDataid());
        static::assertSame("testcase {$hiddenId}, submission {$submitId}", $logged[0]->getExtrainfo());
    }

    public function testNoHintOfATestThatPassed(): void
    {
        $submitId = $this->submission();
        $this->logIn();

        $passedId = $this->testcases[3]->getTestcaseid();
        $this->client->request('POST', "/team/submission/{$submitId}/hint/{$passedId}");
        static::assertResponseStatusCodeSame(404);
    }

    public function testHintsRightAway(): void
    {
        $this->withChangedConfiguration('show_testcase_hints', 2, function () {
            $submitId = $this->submission();
            $this->logIn();

            $crawler = $this->client->request('GET', "/team/submission/{$submitId}");
            static::assertSelectorTextContains('#testcaseHints', 'Read the sample statement again.');
            static::assertSelectorTextContains('#testcaseHints', 'What about negative numbers?');
            static::assertSelectorTextNotContains('#testcaseHints', 'Very large input.');
            static::assertCount(0, $crawler->filter('#testcaseHints [data-hint-url]'));
        });
    }

    public function testNoHintsWhenSwitchedOff(): void
    {
        $this->withChangedConfiguration('show_testcase_hints', 0, function () {
            $submitId = $this->submission();
            $this->logIn();

            $this->client->request('GET', "/team/submission/{$submitId}");
            static::assertSelectorNotExists('#testcaseHints');

            $hiddenId = $this->testcases[2]->getTestcaseid();
            $this->client->request('POST', "/team/submission/{$submitId}/hint/{$hiddenId}");
            static::assertResponseStatusCodeSame(404);
        });
    }

    public function testSampleTestsOneByOne(): void
    {
        $submitId = $this->submission();
        $this->logIn();

        $crawler = $this->client->request('GET', "/team/submission/{$submitId}");
        $badges = $crawler->filter('#sampleTestResults .sample-test-result');
        static::assertCount(1, $badges);
        static::assertStringContainsString('text-bg-danger', $badges->attr('class'));
        static::assertSame('wrong-answer', $badges->attr('title'));
    }
}
