<?php

declare(strict_types=1);

namespace App\Model;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Api\Provider\IntegrationTypeProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'integration-type',
    operations: [
        new Get(
            uriTemplate: '/integration-types/{id}',
        ),
        new GetCollection(),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
    provider: IntegrationTypeProvider::class,
)]
class IntegrationType
{
    private const string GROUP_READ = 'int-t:r';

    #[ApiProperty(identifier: true)]
    #[Groups(self::GROUP_READ)]
    public ?string $id = null;

    #[Groups(self::GROUP_READ)]
    public string $name = '';

    #[Groups(self::GROUP_READ)]
    public string $displayName = '';

    #[Groups(self::GROUP_READ)]
    public string $description = '';

    /**
     * The catalog categories, the first one being the main one.
     *
     * @var string[]
     */
    #[Groups(self::GROUP_READ)]
    public array $categories = [];

    /**
     * False when the integration can also be set up on the whole instance (without workspace).
     */
    #[Groups(self::GROUP_READ)]
    public bool $requiresWorkspace = true;

    /**
     * Where the integration takes part: "workflow" and/or the client contexts ("asset-view", "basket").
     *
     * @var string[]
     */
    #[Groups(self::GROUP_READ)]
    public array $features = [];

    #[Groups(self::GROUP_READ)]
    public string $reference = '';

    /**
     * The configuration tree described for the form (see ConfigSchemaDumper).
     *
     * @var array<string, mixed>
     */
    #[Groups(self::GROUP_READ)]
    public array $schema = [];

    /**
     * Extra reference sections (e.g. sub-modules documentation).
     *
     * @var array<array{name: string, description: string|null, reference: string}>
     */
    #[Groups(self::GROUP_READ)]
    public array $references = [];

    public function getId(): ?string
    {
        return $this->id;
    }

    public static function normalizeId(string $id): string
    {
        return str_replace('.', '--', $id);
    }

    public static function denormalizeId(string $id): string
    {
        return str_replace('--', '.', $id);
    }
}
