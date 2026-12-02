<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\API;

use App\DataFixtures\Test\AddLocationToTeamFixture;
use App\Entity\Team;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class TeamControllerTest extends BaseTestCase
{
    protected ?string $apiEndpoint = 'teams';

    protected array $expectedObjects = [
        'exteam' => [
            'organization_id' => 'utrecht',
            'group_ids'       => ['participants'],
            'affiliation'     => 'Utrecht University',
            'nationality'     => 'NLD',
            'id'              => 'exteam',
            'icpc_id'         => 'exteam',
            'name'            => 'Example teamname',
            'display_name'    => null,
            'members'         => null,
            'photo'           => null,
            'location'        => ['description' => 'Utrecht'],
        ],
    ];

    protected static array $fixtures = [AddLocationToTeamFixture::class];

    protected array $expectedAbsent = ['4242', 'nonexistent'];

    protected ?string $objectClassForExternalId = Team::class;

    public function testLogoManagement(): void
    {
        // Note: we are doing this as admin as we require privileges

        // First, make sure we have no photo
        $id = 2;
        if ($this->objectClassForExternalId !== null) {
            $id = $this->resolveEntityId($this->objectClassForExternalId, (string)$id);
        }
        $url = $this->helperGetEndpointURL($this->apiEndpoint, (string)$id);
        $object = $this->verifyApiJsonResponse('GET', $url, 200, 'admin');
        self::assertArrayNotHasKey('photo', $object);

        // Uploading one is refused: they are managed in git (AssetUpdateService::MANAGED_IN_GIT).
        $file = new UploadedFile(__DIR__ . '/../../../../public/images/teams/domjudge.jpg', 'domjudge.jpg');
        $response = $this->verifyApiJsonResponse('POST', $url . '/photo', 400, 'admin', null, ['photo' => $file]);
        self::assertStringContainsString('managed in git', $response['message']);

        // So is deleting one.
        $this->verifyApiJsonResponse('DELETE', $url . '/photo', 400, 'admin');

        $object = $this->verifyApiJsonResponse('GET', $url, 200, 'admin');
        self::assertArrayNotHasKey('photo', $object);
    }
}
