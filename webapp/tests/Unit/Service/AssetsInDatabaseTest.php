<?php declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Asset;
use App\Entity\Team;
use App\Service\AssetUpdateService;
use App\Service\DOMJudgeService;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploaded logos, team photos and banners are kept in the database too, and written back to the
 * files DOMjudge serves (domjudge:assets:restore, run at every container start).
 */
class AssetsInDatabaseTest extends BaseTestCase
{
    public function testAnUploadedPhotoComesBackFromTheDatabase(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $dj = static::getContainer()->get(DOMJudgeService::class);
        $assets = static::getContainer()->get(AssetUpdateService::class);
        $team = $em->getRepository(Team::class)->findOneBy(['name' => 'Example teamname']);
        $photo = __DIR__ . '/../../../public/images/teams/domjudge.jpg';
        $copy = tempnam(sys_get_temp_dir(), 'photo');
        copy($photo, $copy);

        // Upload: the file DOMjudge serves, and the database.
        $team->setPhotoFile(new UploadedFile($copy, 'photo.jpg', 'image/jpeg', null, true));
        $assets->updateAssets($team);
        $path = $dj->assetPath($team->getExternalid(), 'team', true, 'jpg');
        self::assertFileEquals($photo, $path);
        $asset = $em->getRepository(Asset::class)->findOneBy(['type' => 'team', 'externalid' => $team->getExternalid()]);
        self::assertNotNull($asset);
        self::assertSame('jpg', $asset->getExtension());
        self::assertSame(file_get_contents($photo), $asset->getContent());

        // A new container has no file; the restore at its start writes it back.
        unlink($path);
        $restore = new CommandTester((new Application(static::$kernel))->find('domjudge:assets:restore'));
        self::assertSame(Command::SUCCESS, $restore->execute([]));
        self::assertStringContainsString('1 of 1', $restore->getDisplay());
        self::assertFileEquals($photo, $path);

        // Nothing to do when the file is right.
        $restore->execute([]);
        self::assertStringContainsString('0 of 1', $restore->getDisplay());

        // Deleting the photo removes it from the database too, so it does not come back.
        $team->setPhotoFile(null);
        $team->setClearPhoto(true);
        $assets->updateAssets($team);
        self::assertFileDoesNotExist($path);
        self::assertNull($em->getRepository(Asset::class)->findOneBy(['type' => 'team', 'externalid' => $team->getExternalid()]));
        $restore->execute([]);
        self::assertFileDoesNotExist($path);
    }
}
