<?php

declare(strict_types=1);

namespace App\Elasticsearch\Listener\Dto;

final readonly class AssetPermissionsDTO
{
    /**
     * @param string[] $collectionPaths
     * @param string[] $storyCollectionPaths
     * @param string[] $stories
     */
    public function __construct(
        public int $privacy,
        public PermissionsDTO $permissions,
        public array $collectionPaths,
        public array $storyCollectionPaths,
        public array $stories,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toDocument(): array
    {
        return [
            'privacy' => $this->privacy,
            'users' => $this->permissions->users,
            'groups' => $this->permissions->groups,
            'deleteGroups' => $this->permissions->deleteGroups,
            'deleteUsers' => $this->permissions->deleteUsers,
            'quarantineGroups' => $this->permissions->quarantineGroups,
            'quarantineUsers' => $this->permissions->quarantineUsers,
            'collectionPaths' => $this->collectionPaths,
            'storyCollectionPaths' => $this->storyCollectionPaths,
            'stories' => $this->stories,
        ];
    }
}
