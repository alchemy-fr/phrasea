<?php

declare(strict_types=1);

namespace App\Entity\SavedSearch;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Model\Input\RecentSearchInput;
use App\Api\Model\Output\RecentSearchOutput;
use App\Api\Processor\ClearRecentSearchesProcessor;
use App\Api\Processor\RecentSearchProcessor;
use App\Api\Provider\RecentSearchCollectionProvider;
use App\Entity\Traits\OwnerIdTrait;
use App\Repository\SavedSearch\RecentSearchRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;

/**
 * A search run by a user, kept to be replayed from the search bar: the most recent ones of each
 * user only (see RecentSearchProcessor::MAX_PER_USER).
 */
#[ApiResource(
    shortName: 'recent-search',
    operations: [
        new GetCollection(
            parameters: [
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Number of searches (default 20, max 50)',
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            description: 'Records a search run by the current user: a search already recorded is moved to the top',
            input: RecentSearchInput::class,
            processor: RecentSearchProcessor::class,
        ),
        new Delete(
            security: 'is_granted("'.AbstractVoter::DELETE.'", object)',
        ),
        new Post(
            uriTemplate: '/recent-searches/clear',
            status: 204,
            description: 'Clears the recent searches of the current user',
            input: false,
            output: false,
            read: false,
            name: 'clear_recent_searches',
            processor: ClearRecentSearchesProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
    output: RecentSearchOutput::class,
    provider: RecentSearchCollectionProvider::class,
    security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
)]
#[ORM\Entity(repositoryClass: RecentSearchRepository::class)]
#[ORM\UniqueConstraint(name: 'recent_search_owner_hash_uniq', columns: ['owner_id', 'hash'])]
#[ORM\Index(columns: ['owner_id', 'used_at'], name: 'recent_search_owner_used_idx')]
class RecentSearch extends AbstractUuidEntity
{
    use OwnerIdTrait;
    use CreatedAtTrait;

    final public const string GROUP_READ = 'recent-search:r';

    /**
     * The search: {query, conditions, sortBy}, as the search bar sends it.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $data = [];

    /**
     * Identifies the search of a user whatever its sort and the IDs of its conditions (see hashData()).
     */
    #[ORM\Column(type: Types::STRING, length: 40, nullable: false)]
    private ?string $hash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: false)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(UuidInterface|string|null $id = null)
    {
        parent::__construct($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setData(array $data): void
    {
        $this->data = $data;
        $this->hash = self::hashData($data);
    }

    public function getHash(): ?string
    {
        return $this->hash;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function setUsedAt(\DateTimeImmutable $usedAt): void
    {
        $this->usedAt = $usedAt;
    }

    /**
     * Two searches are the same when their text and their conditions (in the same order, with the
     * same inversion and activation) are: the client IDs of the conditions and the sort are left out.
     *
     * @param array<string, mixed> $data
     */
    public static function hashData(array $data): string
    {
        $conditions = array_map(static fn (mixed $condition): array => [
            'query' => \is_array($condition) ? (string) ($condition['query'] ?? '') : '',
            'inversed' => \is_array($condition) && !empty($condition['inversed']),
            'disabled' => \is_array($condition) && !empty($condition['disabled']),
        ], array_values(\is_array($data['conditions'] ?? null) ? $data['conditions'] : []));

        return sha1(json_encode([
            'query' => trim((string) ($data['query'] ?? '')),
            'conditions' => $conditions,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
