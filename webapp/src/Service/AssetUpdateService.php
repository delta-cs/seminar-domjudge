<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Asset;
use App\Entity\AssetEntityInterface;
use App\Entity\Contest;
use App\Entity\Team;
use App\Entity\TeamAffiliation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

class AssetUpdateService
{
    public function __construct(
        protected readonly DOMJudgeService $dj,
        protected readonly EventLogService $eventLog,
        protected readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Update assets for the given entity.
     *
     * As upstream, the files in webapp/public/images/ are what DOMjudge serves. The fork also keeps
     * each upload in the database (Asset), so it is in the backups and is written back into a new
     * container at its start (domjudge:assets:restore); deleting one removes it there too.
     */
    public function updateAssets(AssetEntityInterface $entity): void
    {
        $fs = new Filesystem();

        foreach ($entity->getAssetProperties() as $assetProperty) {
            $assetPaths = [];
            foreach (DOMJudgeService::MIMETYPE_TO_EXTENSION as $mimetype => $extension) {
                $assetPaths[$mimetype] = $this->dj->fullAssetPath($entity, $assetProperty, $extension);
            }
            if ($entity->isClearAsset($assetProperty)) {
                foreach ($assetPaths as $assetPath) {
                    if (file_exists($assetPath)) {
                        unlink($assetPath);
                    }
                }
                $this->forget($entity);
            } elseif ($entity->getAssetFile($assetProperty)) {
                $file = $entity->getAssetFile($assetProperty);
                $assetPath = $assetPaths[$file->getMimeType()];
                $fs->copy($file->getRealPath(), $assetPath);
                $this->remember($entity, DOMJudgeService::MIMETYPE_TO_EXTENSION[$file->getMimeType()],
                    (string)file_get_contents($file->getRealPath()));
            }
        }
    }

    /** The asset type DOMJudgeService::assetPath() uses for this entity. */
    public static function assetType(AssetEntityInterface $entity): ?string
    {
        return match (true) {
            $entity instanceof TeamAffiliation => 'affiliation',
            $entity instanceof Team            => 'team',
            $entity instanceof Contest         => 'contest',
            default                            => null,
        };
    }

    private static function externalId(AssetEntityInterface $entity): ?string
    {
        return $entity instanceof TeamAffiliation || $entity instanceof Team || $entity instanceof Contest
            ? $entity->getExternalid() : null;
    }

    private function remember(AssetEntityInterface $entity, string $extension, string $content): void
    {
        $type = self::assetType($entity);
        $externalid = self::externalId($entity);
        if ($type === null || $externalid === null) {
            return;
        }
        $asset = $this->em->getRepository(Asset::class)->findOneBy(['type' => $type, 'externalid' => $externalid])
            ?? new Asset($type, $externalid);
        $asset->setImage($extension, $content);
        $this->em->persist($asset);
        $this->em->flush();
    }

    private function forget(AssetEntityInterface $entity): void
    {
        $type = self::assetType($entity);
        $externalid = self::externalId($entity);
        $asset = $type === null || $externalid === null ? null : $this->em->getRepository(Asset::class)
            ->findOneBy(['type' => $type, 'externalid' => $externalid]);
        if ($asset) {
            $this->em->remove($asset);
            $this->em->flush();
        }
    }
}
