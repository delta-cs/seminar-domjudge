<?php declare(strict_types=1);

namespace App\Command;

use App\Entity\Asset;
use App\Service\DOMJudgeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes the uploaded logos, team photos and contest banners from the database (Asset) into
 * webapp/public/images/, where DOMjudge serves them from. The domserver image runs it at every start,
 * so a new container has them all; files that are already right are left alone.
 */
#[AsCommand(
    name: 'domjudge:assets:restore',
    description: 'Write the uploaded logos, team photos and banners from the database to webapp/public/images'
)]
class RestoreAssetsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DOMJudgeService $dj,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $fs = new Filesystem();
        $written = 0;

        /** @var Asset[] $assets */
        $assets = $this->em->getRepository(Asset::class)->findAll();
        foreach ($assets as $asset) {
            $path = $this->dj->assetPath($asset->getExternalid(), $asset->getType(), true, $asset->getExtension());
            if ($path === null) {
                continue;
            }
            // An earlier upload of the same item in another format would be served instead.
            foreach (DOMJudgeService::MIMETYPE_TO_EXTENSION as $extension) {
                $other = $this->dj->assetPath($asset->getExternalid(), $asset->getType(), true, $extension);
                if ($extension !== $asset->getExtension() && $other !== null && is_file($other)) {
                    $fs->remove($other);
                }
            }
            if (!is_file($path) || hash_file('sha256', $path) !== hash('sha256', $asset->getContent())) {
                $fs->dumpFile($path, $asset->getContent());
                $written++;
            }
        }

        $io->text(sprintf('%d of %d uploaded logos, photos and banners written.', $written, count($assets)));
        return Command::SUCCESS;
    }
}
