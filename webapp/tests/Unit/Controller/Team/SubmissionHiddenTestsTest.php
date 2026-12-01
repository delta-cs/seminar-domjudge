<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Team;

use App\Tests\Unit\BaseTestCase;
use Generator;

/**
 * The team submission page tells teams how they did on the hidden tests (#186, #111).
 * The demo problem fltcmp has one sample test and three hidden ones.
 */
class SubmissionHiddenTestsTest extends BaseTestCase
{
    use JudgedSubmissionTrait;

    protected array $roles = ['team'];

    /**
     * @dataProvider summaryProvider
     *
     * @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $runResults sample, then hidden 1-3; null = not run
     */
    public function testSummary(string $result, array $runResults, string $expected, bool $warning): void
    {
        $submitId = $this->judgedSubmission($result, $runResults);
        $this->logIn();

        $this->client->request('GET', "/team/submission/{$submitId}");

        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('#hiddenTestSummary', $expected);
        // The result comes with what it means (#130).
        static::assertSelectorExists('#resultExplanation');
        if ($warning) {
            static::assertSelectorExists('#hiddenTestSummary .alert-warning');
        } else {
            static::assertSelectorNotExists('#hiddenTestSummary .alert-warning');
        }
    }

    public function summaryProvider(): Generator
    {
        yield 'samples pass, hidden fail' => ['wrong-answer', ['correct', 'correct', 'wrong-answer', 'run-error'],
            'All sample tests passed, but your program failed on hidden tests: 2 of 3 failed.', true];
        yield 'lazy judging stopped on a hidden test' => ['wrong-answer', ['correct', 'correct', 'wrong-answer', null],
            '1 of 3 failed. 1 did not run, because judging stopped at the first failed test.', true];
        yield 'sample fails too' => ['wrong-answer', ['wrong-answer', 'correct', 'wrong-answer', 'correct'],
            'Hidden tests: 1 of 3 failed.', false];
        yield 'lazy judging stopped on the sample' => ['wrong-answer', ['wrong-answer', null, null, null],
            'Hidden tests: not run, because judging stopped at the first failed test.', false];
        yield 'everything passes' => ['correct', ['correct', 'correct', 'correct', 'correct'],
            'Hidden tests: all 3 passed.', false];
    }

    /**
     * Hovering a result in the team's submission list explains it (#130).
     */
    public function testSubmissionListExplainsResult(): void
    {
        $this->judgedSubmission('timelimit', ['correct', 'timelimit', null, null]);
        $this->logIn();
        $this->client->followRedirects();

        $this->client->request('GET', '/team');

        static::assertResponseIsSuccessful();
        static::assertSelectorExists('a[title^="Your program ran longer than the time limit"]');
    }

    public function testNoSummaryForCompilerError(): void
    {
        $submitId = $this->judgedSubmission('compiler-error', [null, null, null, null]);
        $this->logIn();

        $this->client->request('GET', "/team/submission/{$submitId}");

        static::assertResponseIsSuccessful();
        static::assertSelectorNotExists('#hiddenTestSummary');
    }
}
