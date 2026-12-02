<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\API;

use App\DataFixtures\Test\SampleAffiliationsFixture;
use App\Entity\TeamAffiliation;
use App\Service\ConfigurationService;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class OrganizationControllerTest extends BaseTestCase
{
    protected ?string $apiEndpoint = 'organizations';
    protected ?string $entityClass = TeamAffiliation::class;

    protected array $expectedObjects = [
        'utrecht'                                     => [
            'icpc_id'      => null,
            'shortname'    => 'UU',
            'id'           => 'utrecht',
            'name'         => 'UU',
            'formal_name'  => 'Utrecht University',
            'country'      => 'NLD',
            'country_flag' => [
                [
                    'href'     => 'country-flags/NLD/4x3',
                    'mime'     => 'image/svg+xml',
                    'width'    => 640,
                    'height'   => 480,
                    'filename' => 'country-flag-4x3.svg',
                ],
                [
                    'href'     => 'country-flags/NLD/1x1',
                    'mime'     => 'image/svg+xml',
                    'width'    => 512,
                    'height'   => 512,
                    'filename' => 'country-flag-1x1.svg',
                ],
            ],
            'logo'         => null,
        ],
        SampleAffiliationsFixture::class . ':0' => [
            'icpc_id'      => '1234',
            'name'         => 'FAU',
            'formal_name'  => 'Friedrich-Alexander-Universität Erlangen-Nürnberg',
            'country'      => 'DEU',
            'country_flag' => [
                [
                    'href'     => 'country-flags/DEU/4x3',
                    'mime'     => 'image/svg+xml',
                    'width'    => 640,
                    'height'   => 480,
                    'filename' => 'country-flag-4x3.svg',
                ],
                [
                    'href'     => 'country-flags/DEU/1x1',
                    'mime'     => 'image/svg+xml',
                    'width'    => 512,
                    'height'   => 512,
                    'filename' => 'country-flag-1x1.svg',
                ],
            ],
        ],
        SampleAffiliationsFixture::class . ':1' => [
            'icpc_id'      => 'abc-icpc-id',
            'name'         => 'ABC',
            'formal_name'  => 'Affiliation without country',
            'country'      => null,
            'country_flag' => null,
        ],
    ];

    protected ?string $objectClassForExternalId = TeamAffiliation::class;

    protected array $expectedAbsent = ['4242', 'nonexistent'];

    protected static array $fixtures = [SampleAffiliationsFixture::class];

    public function testList(): void
    {
        // Remove country and country flag if not enabled.
        $showFlags = static::getContainer()->get(ConfigurationService::class)->get('show_flags');
        if (!$showFlags) {
            foreach ($this->expectedObjects as &$object) {
                $object['country'] = null;
                $object['country_flag'] = null;
            }
            unset($object);
        }
        parent::testList();
    }

    /**
     * @dataProvider provideSingle
     */
    public function testSingle(int|string $id, array $expectedProperties): void
    {
        // Remove country and country flag if not enabled.
        $showFlags = static::getContainer()->get(ConfigurationService::class)->get('show_flags');
        if (!$showFlags) {
            $expectedProperties['country'] = null;
            $expectedProperties['country_flag'] = null;
        }
        parent::testSingle($id, $expectedProperties);
    }

    /**
     * Test that when we disable showing country flags, the country and flag of an affiliation are not exposed.
     */
    public function testCountryAbsentWhenDisabled(): void
    {
        $this->withChangedConfiguration('show_flags', false, function () {
            $apiEndpoint = $this->apiEndpoint;
            $contestId = $this->getDemoContestId();
            // The hardcoded 1 here is the team affiliation from the TeamAffiliationFixture example data fixture.
            $organizationId = 'utrecht';
            $response = $this->verifyApiJsonResponse('GET', "/contests/$contestId/$apiEndpoint/$organizationId", 200);

            static::assertArrayNotHasKey('country', $response);
            static::assertArrayNotHasKey('country_flag', $response);
        });
    }

    public function testLogoManagement(): void
    {
        // Note: we are doing this as admin as we require privileges

        // First, make sure we have no logo
        $id = 1;
        if ($this->objectClassForExternalId !== null) {
            $id = $this->resolveEntityId($this->objectClassForExternalId, (string)$id);
        }
        $url = $this->helperGetEndpointURL($this->apiEndpoint, (string)$id);
        $object = $this->verifyApiJsonResponse('GET', $url, 200, 'admin');
        self::assertArrayNotHasKey('logo', $object);

        // Uploading one is refused: they are managed in git (AssetUpdateService::MANAGED_IN_GIT).
        $file = new UploadedFile(__DIR__ . '/../../../../public/js/hv.png', 'hv.png');
        $response = $this->verifyApiJsonResponse('POST', $url . '/logo', 400, 'admin', null, ['logo' => $file]);
        self::assertStringContainsString('managed in git', $response['message']);

        // So is deleting one.
        $this->verifyApiJsonResponse('DELETE', $url . '/logo', 400, 'admin');

        $object = $this->verifyApiJsonResponse('GET', $url, 200, 'admin');
        self::assertArrayNotHasKey('logo', $object);
    }

    public function testFilterList(): void
    {
        // Remove country and country flag if not enabled.
        $showFlags = static::getContainer()->get(ConfigurationService::class)->get('show_flags');
        if (!$showFlags) {
            foreach ($this->expectedObjects as &$object) {
                $object['country'] = null;
                $object['country_flag'] = null;
            }
            unset($object);
        }
        if (($apiEndpoint = $this->apiEndpoint) === null) {
            static::markTestSkipped('No endpoint defined.');
        }
        foreach (['NLD','USA','DEU'] as $country) {
            $url = $this->helperGetEndpointURL($apiEndpoint).'?country='.$country;

            $objects = $this->verifyApiJsonResponse('GET', $url, 200, $this->apiUser);

            static::assertIsArray($objects);
            foreach ($this->expectedObjects as $expectedObjectId => $expectedObject) {
                $filteredAway = true;
                if ($expectedObject['country'] === $country) {
                    $filteredAway = false;
                }
                foreach ($this->entityReferences as $field => $class) {
                    $expectedObject[$field] = $this->resolveEntityId($class, $expectedObject[$field]);
                }

                $expectedObjectId = $this->resolveReference($expectedObjectId);
                if ($this->objectClassForExternalId !== null) {
                    $expectedObjectId = $this->resolveEntityId($this->objectClassForExternalId, (string)$expectedObjectId);
                }
                $object = null;
                foreach ($objects as $potentialObject) {
                    if ($potentialObject['id'] == $expectedObjectId) {
                        $object = $potentialObject;
                        break;
                    }
                }
                if ($filteredAway) {
                    static::assertNull($object);
                } else {
                    static::assertNotNull($object);
                    static::assertEquals($expectedObjectId, $object['id']);
                    foreach ($expectedObject as $key => $value) {
                        // Null values can also be absent.
                        static::assertEquals($value, $object[$key] ?? null, $key . ' has correct value.');
                    }
                }
            }
        }
    }

    public function testNewAddedOrganization(): void
    {
        $myURL = $this->helperGetEndpointURL($this->apiEndpoint);
        $objectsBeforeTest = $this->verifyApiJsonResponse('GET', $myURL, 200, $this->apiUser);

        $newOrganizationPostData = ['shortname' => 'newOrg',
                                    'icpc_id' => '9099',
                                    'formal_name' => 'newOrgWithName',
                                    'country' => 'NLD'];

        $url = $this->helperGetEndpointURL('organizations');
        $this->verifyApiJsonResponse('POST', $url, 201, 'admin', $newOrganizationPostData);

        $objectsAfterTest  = $this->verifyApiJsonResponse('GET', $myURL, 200, $this->apiUser);
        $newItems = array_map('unserialize', array_diff(array_map('serialize', $objectsAfterTest), array_map('serialize', $objectsBeforeTest)));
        self::assertEquals(1, count($newItems));
        $listKey = array_keys($newItems)[0];
        foreach ($newOrganizationPostData as $key => $value) {
            self::assertEquals($newItems[$listKey][$key], $value);
        }
    }
}
