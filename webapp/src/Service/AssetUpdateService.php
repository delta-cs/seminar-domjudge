<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\AssetEntityInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Logos of affiliations, team photos and contest banners are managed in git: files in
 * webapp/public/images/{affiliations,teams,banners}/, named by the external ID, built into the image.
 * Uploading or deleting them through the jury interface or the API would only change the running
 * container, and be lost with the next image, so it is refused.
 */
class AssetUpdateService
{
    final public const MANAGED_IN_GIT = 'Logos, team photos and banners are managed in git: add them as '
        . 'webapp/public/images/{affiliations,teams,banners}/<external ID>.{png,jpg,svg} (see docker/README.md).';

    public function updateAssets(AssetEntityInterface $entity): void
    {
        foreach ($entity->getAssetProperties() as $assetProperty) {
            if ($entity->isClearAsset($assetProperty) || $entity->getAssetFile($assetProperty)) {
                throw new BadRequestHttpException(self::MANAGED_IN_GIT);
            }
        }
    }
}
