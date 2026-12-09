<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Publication;
use App\Entity\PublicationProfile;
use App\Tests\Unit\PublicationConfiguratorTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * The configuration of a publication merged with the one of its profile.
 */
class PublicationProfileConfigTest extends TestCase
{
    use PublicationConfiguratorTrait;

    /**
     * @param array<string, mixed> $publicationOptions
     * @param array<string, mixed> $profileOptions
     * @param array<string, mixed> $expectations       the expected value of each property path of the publication
     */
    #[DataProvider('publicationAndProfilesProvider')]
    public function testPublicationConfig(array $publicationOptions, array $profileOptions, array $expectations): void
    {
        $profile = new PublicationProfile();
        $this->configureProfile($profile, $profileOptions);
        $publication = new Publication();
        $this->configurePublication($publication, array_merge(
            $publicationOptions,
            [
                'profile' => $profile,
            ]
        ));

        $propertyAccessor = PropertyAccess::createPropertyAccessor();

        foreach ($expectations as $propertyPath => $expectedValue) {
            $this->assertEquals(json_encode($expectedValue, JSON_THROW_ON_ERROR), json_encode($propertyAccessor->getValue($publication, $propertyPath), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function publicationAndProfilesProvider(): array
    {
        return [
            [
                [],
                [],
                [
                    'enabled' => true,
                ],
            ],
            [
                [
                    'enabled' => false,
                ],
                [],
                [
                    'enabled' => false,
                ],
            ],

            [
                [
                    'enabled' => true,
                ],
                [
                    'enabled' => false,
                ],
                [
                    'enabled' => true,
                ],
            ],

            [
                [
                    'enabled' => false,
                ],
                [
                    'enabled' => false,
                ],
                [
                    'enabled' => false,
                    'securityMethod' => null,
                ],
            ],

            [
                [
                    'enabled' => true,
                ],
                [
                    'enabled' => null,
                ],
                [
                    'enabled' => true,
                ],
            ],

            [
                [
                    'enabled' => null,
                ],
                [
                    'enabled' => true,
                ],
                [
                    'enabled' => true,
                ],
            ],

            [
                [
                    'enabled' => null,
                ],
                [
                    'enabled' => false,
                ],
                [
                    'enabled' => false,
                ],
            ],

            [
                [
                    'enabled' => null,
                ],
                [
                    'enabled' => null,
                ],
                [
                    'enabled' => false,
                ],
            ],

            [
                [
                    'enabled' => false,
                ],
                [
                    'enabled' => null,
                ],
                [
                    'enabled' => false,
                ],
            ],

            [
                [
                    'password' => 'xxx',
                ],
                [
                ],
                [
                    'securityMethod' => 'password',
                ],
            ],

            [
                [
                ],
                [
                    'password' => 'xxx',
                ],
                [
                    'securityMethod' => 'password',
                ],
            ],

            [
                [
                    'css' => '.publication {}',
                ],
                [
                    'css' => '.profile {}',
                ],
                [
                    'css' => '.publication {}'."\n".'.profile {}',
                ],
            ],

            [
                [
                    'mapOptions' => ['lat' => 2.31],
                ],
                [
                    'mapOptions' => ['lat' => 2.32],
                ],
                [
                    'mapOptions' => ['lat' => 2.31],
                ],
            ],

            [
                [
                    'mapOptions' => [],
                ],
                [
                    'mapOptions' => [],
                ],
                [
                    'mapOptions' => [],
                ],
            ],

            [
                [
                    'mapOptions' => [],
                ],
                [
                    'mapOptions' => ['lat' => 2.32],
                ],
                [
                    'mapOptions' => ['lat' => 2.32],
                ],
            ],

            [
                [
                    'mapOptions' => ['lat' => 2.31],
                ],
                [
                ],
                [
                    'mapOptions' => ['lat' => 2.31],
                ],
            ],
        ];
    }
}
