<?php

declare(strict_types=1);

namespace App\Elasticsearch\BuiltInAttribute;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Attribute\Type\KeywordAttributeType;
use App\Entity\Core\Asset;
use App\Service\User\IdentityLookup;
use App\Service\User\IdentityUnavailableException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsTaggedItem(index: self::KEY)]
final class OwnerBuiltInAttribute extends AbstractBuiltInAttribute
{
    use SecurityAwareTrait;

    public const string KEY = '@owner';

    public function __construct(
        private readonly IdentityLookup $identityLookup,
        #[Autowire(env: 'API_ASSET_OWNER_PROPERTY_REQUIRED_ROLE')]
        private readonly string $ownerPropertyRequiredRole,

    ) {
    }

    /**
     * @param array<array<string, mixed>> $buckets
     *
     * @return array<array<string, mixed>|null>
     *
     * @throws IdentityUnavailableException
     */
    #[\Override]
    public function normalizeBuckets(array $buckets): array
    {
        $users = $this->identityLookup->getUsersByIds(array_map(fn (array $bucket): string => $bucket['key'], $buckets));

        return array_map(function (array $bucket) use ($users): ?array {
            $user = $users[$bucket['key']] ?? null;
            if (null === $user) {
                return null;
            }

            $newKey = [
                'value' => $bucket['key'],
                'label' => $this->resolveLabel($user),
            ];

            $bucket['key'] = $newKey;

            return $bucket;
        }, $buckets);
    }

    /**
     * @param array<string, mixed>|null $value
     */
    #[\Override]
    public function resolveLabel(mixed $value): string
    {
        if (null === $value) {
            return 'User not found';
        }

        return $value['username'] ?? $value['id'];
    }

    #[\Override]
    public function getType(): string
    {
        return KeywordAttributeType::NAME;
    }

    /**
     * @return array{id: string, username: string}|null
     */
    protected function resolveCollectionItem(mixed $item): ?array
    {
        if (empty($item)) {
            return null;
        }

        try {
            $users = $this->identityLookup->getUsersByIds([$item]);
        } catch (IdentityUnavailableException) {
            return [
                'id' => $item,
                'username' => $item,
            ];
        }

        return [
            'id' => $item,
            'username' => $this->resolveLabel($users[$item] ?? null),
        ];
    }

    #[\Override]
    protected function resolveKey(mixed $value): string
    {
        return (string) $value['id'];
    }

    public static function getName(): string
    {
        return 'ownerId';
    }

    public static function getKey(): string
    {
        return self::KEY;
    }

    public function getValueFromAsset(Asset $asset): mixed
    {
        return $asset->getOwnerId();
    }

    protected function getAggregationTranslationKey(): string
    {
        return 'owner';
    }

    #[\Override]
    public function isFacet(): bool
    {
        return true;
    }

    #[\Override]
    public function isEnabled(): bool
    {
        return empty($this->ownerPropertyRequiredRole) || $this->hasRole($this->ownerPropertyRequiredRole);
    }
}
