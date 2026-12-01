<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Team;

use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\Judging;
use App\Entity\JudgingRun;
use App\Entity\Language;
use App\Entity\Submission;
use App\Entity\Testcase;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A judged submission of the demo team for the demo problem fltcmp, which has one sample test
 * and three hidden ones.
 */
trait JudgedSubmissionTrait
{
    /**
     * @param array<?string> $runResults
     */
    protected function judgedSubmission(string $result, array $runResults): int
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        /** @var ContestProblem $contestProblem */
        $contestProblem = $contest->getProblems()
            ->filter(fn(ContestProblem $cp) => $cp->getProblem()->getExternalid() === 'fltcmp')
            ->first();
        $team = $em->getRepository(User::class)->findOneBy(['username' => 'demo'])->getTeam();

        /** @var Testcase[] $testcases */
        $testcases = $em->getRepository(Testcase::class)
            ->findBy(['problem' => $contestProblem->getProblem()], ['ranknumber' => 'ASC']);
        static::assertSame([true, false, false, false], array_map(fn(Testcase $t) => $t->getSample(), $testcases));

        $time = $contest->getStarttime() + 60;
        $submission = (new Submission())
            ->setContest($contest)
            ->setTeam($team)
            ->setContestProblem($contestProblem)
            ->setProblem($contestProblem->getProblem())
            ->setLanguage($em->getRepository(Language::class)->find('c'))
            ->setSubmittime($time);
        $judging = (new Judging())
            ->setContest($contest)
            ->setSubmission($submission)
            ->setStarttime($time)
            ->setEndtime($time + 5)
            ->setResult($result);
        $submission->addJudging($judging);
        $em->persist($submission);
        $em->persist($judging);
        foreach ($testcases as $i => $testcase) {
            if ($runResults[$i] === null) {
                continue;
            }
            $run = (new JudgingRun())
                ->setJudging($judging)
                ->setTestcase($testcase)
                ->setRunresult($runResults[$i])
                ->setRuntime(0.1)
                ->setEndtime($time + 1);
            $em->persist($run);
        }
        $em->flush();

        return $submission->getSubmitid();
    }
}
