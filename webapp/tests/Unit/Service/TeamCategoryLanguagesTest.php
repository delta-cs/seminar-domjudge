<?php declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Contest;
use App\Entity\Language;
use App\Entity\Problem;
use App\Entity\SubmissionSource;
use App\Entity\Team;
use App\Service\DOMJudgeService;
use App\Service\SubmissionService;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A team category can restrict the languages its teams use (#136).
 */
class TeamCategoryLanguagesTest extends BaseTestCase
{
    private EntityManagerInterface $em;
    private Contest $contest;
    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->contest = $this->em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $this->team = $this->em->getRepository(Team::class)->findOneBy(['name' => 'DOMjudge']);
    }

    private function restrictCategoryTo(string ...$langids): void
    {
        foreach ($langids as $langid) {
            $this->team->getCategory()->addLanguage($this->em->getRepository(Language::class)->find($langid));
        }
        $this->em->flush();
    }

    /** @return string[] */
    private function allowedLangids(?Team $team): array
    {
        $languages = static::getContainer()->get(DOMJudgeService::class)
            ->getAllowedLanguagesForContest($this->contest, $team);
        return array_map(fn(Language $language) => $language->getLangid(), $languages);
    }

    public function testCategoryWithoutLanguagesAllowsTheContestLanguages(): void
    {
        self::assertSame($this->allowedLangids(null), $this->allowedLangids($this->team));
        self::assertContains('cpp', $this->allowedLangids($this->team));
    }

    public function testCategoryNarrowsTheContestLanguages(): void
    {
        $this->restrictCategoryTo('c');

        self::assertSame(['c'], $this->allowedLangids($this->team));
        // Without a team, nothing changes.
        self::assertContains('cpp', $this->allowedLangids(null));
    }

    public function testCategoryNeverAddsLanguages(): void
    {
        $this->contest->addLanguage($this->em->getRepository(Language::class)->find('c'));
        $this->restrictCategoryTo('c', 'cpp');

        self::assertSame(['c'], $this->allowedLangids($this->team));
    }

    public function testSubmittingInALanguageTheCategoryDoesNotAllowFails(): void
    {
        $this->restrictCategoryTo('c');
        $problem = $this->em->getRepository(Problem::class)->findOneBy(['externalid' => 'hello']);
        $submissionService = static::getContainer()->get(SubmissionService::class);

        $submission = $submissionService->submitSolution(
            $this->team, null, $problem, $this->contest, 'c',
            [new UploadedFile(__FILE__, 'hello.c', null, null, true)],
            SubmissionSource::UNKNOWN
        );
        self::assertNotNull($submission);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage("Language 'cpp' not allowed for team category");
        $submissionService->submitSolution(
            $this->team, null, $problem, $this->contest, 'cpp',
            [new UploadedFile(__FILE__, 'hello.cpp', null, null, true)],
            SubmissionSource::UNKNOWN
        );
    }
}
