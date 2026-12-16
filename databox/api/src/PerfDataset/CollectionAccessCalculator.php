<?php

declare(strict_types=1);

namespace App\PerfDataset;

use App\Entity\Core\WorkspaceItemPrivacyInterface;

/**
 * The rows of collection_access, as App\Service\Collection\CollectionAccessService computes them.
 *
 * A collection gets a row for its owner, for each user or group granted VIEW on it and, on
 * a root collection, for the owners of the workspace. A row is dropped when an ancestor
 * already has one for the same user; rows for everyone (NULL user) are never dropped.
 */
final class CollectionAccessCalculator
{
    private const int VIEW = 1;
    private const int OWNER = 128;

    /**
     * @param list<array{id: string, parent: ?int, privacy: int, owner: ?string}>            $collections parents before their children
     * @param list<array{userId: ?string, objectType: string, objectId: ?string, mask: int}> $aces
     *
     * @return list<array{collectionId: string, userId: ?string, privacy: int, path: string}>
     */
    public static function compute(array $collections, string $workspaceId, ?string $workspaceOwnerId, array $aces): array
    {
        $everyone = WorkspaceItemPrivacyInterface::PUBLIC_FOR_USERS;
        $collectionGrants = [];
        $workspaceOwners = [];
        foreach ($aces as $ace) {
            if ('collection' === $ace['objectType'] && null !== $ace['objectId'] && self::VIEW === ($ace['mask'] & self::VIEW)) {
                $collectionGrants[$ace['objectId']][] = $ace['userId'];
            } elseif ('workspace' === $ace['objectType'] && $workspaceId === $ace['objectId'] && self::OWNER === ($ace['mask'] & self::OWNER)) {
                $workspaceOwners[] = $ace['userId'];
            }
        }

        $rows = [];
        $paths = [];
        // Users having a row on the collection or on one of its ancestors
        $covered = [];
        foreach ($collections as $index => $collection) {
            $privacy = $collection['privacy'];
            $parent = $collection['parent'];
            $paths[$index] = (null !== $parent ? $paths[$parent].'.' : '').str_replace('-', 'Z', $collection['id']);

            $users = [];
            $add = static function (?string $userId) use (&$users, $privacy, $everyone): void {
                $key = $userId ?? '';
                $users[$key] = max($users[$key] ?? 0, null === $userId ? max($privacy, $everyone) : $privacy);
            };
            if ($privacy > 0 || null !== $collection['owner']) {
                // An owner-less collection listed to others stands for everyone, at its own privacy
                $users[$collection['owner'] ?? ''] = $privacy;
            }
            foreach ($collectionGrants[$collection['id']] ?? [] as $userId) {
                $add($userId);
            }
            if (null === $parent) {
                foreach ($workspaceOwners as $userId) {
                    $add($userId);
                }
                if (null !== $workspaceOwnerId) {
                    $users[$workspaceOwnerId] = max($users[$workspaceOwnerId] ?? 0, $privacy);
                }
            }

            $inherited = null !== $parent ? $covered[$parent] : [];
            $covered[$index] = $inherited;
            foreach ($users as $key => $userPrivacy) {
                $key = (string) $key;
                if ('' !== $key) {
                    if (isset($inherited[$key])) {
                        continue;
                    }
                    $covered[$index][$key] = true;
                }
                $rows[] = ['collectionId' => $collection['id'], 'userId' => '' === $key ? null : $key, 'privacy' => $userPrivacy, 'path' => $paths[$index]];
            }
        }

        return $rows;
    }
}
