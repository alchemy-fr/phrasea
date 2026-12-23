<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Row shapes shared by the header and the footer of a dump.
 */
final class Rows
{
    public const int USER = 0;
    public const int GROUP = 1;

    public const int VIEW = 1;
    public const int CREATE = 2;
    public const int EDIT = 4;
    public const int DELETE = 8;
    public const int UNDELETE = 16;
    public const int OPERATOR = 32;
    public const int MASTER = 64;
    public const int OWNER = 128;
    public const int SHARE = 256;

    /**
     * Shift turning a permission on an object into the same permission on its children.
     */
    public const int CHILD_SHIFT = 9;

    public const int ALL = 511;

    public static function ts(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    /**
     * @param array<string, mixed> $extra columns overriding the defaults
     *
     * @return array<string, mixed>
     */
    public static function file(string $id, string $workspaceId, string $mime, string $extension, int $size, int $time, ?string $originalName = null, array $extra = []): array
    {
        $ts = self::ts($time);

        return $extra + [
            'id' => $id,
            'workspace_id' => $workspaceId,
            'type' => $mime,
            'size' => $size,
            'checksum' => hash('sha256', $id),
            'path' => sprintf('files/%s/%s/%s/%s/%s.%s', $workspaceId, gmdate('Y/m/d', $time), substr($id, 0, 2), substr($id, 2, 2), $id, $extension),
            'created_at' => $ts,
            'updated_at' => $ts,
            'storage' => 's3_main',
            'path_public' => true,
            'original_name' => $originalName,
            'extension' => $extension,
            'import_pending' => false,
            'detected_type' => $mime,
            'content_rejected' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function ace(string $id, int $userType, ?string $userId, string $objectType, ?string $objectId, int $mask, int $time): array
    {
        return [
            'id' => $id,
            'user_type' => $userType,
            'user_id' => $userId,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'mask' => $mask,
            'created_at' => self::ts($time),
        ];
    }

    /**
     * Search stored by a saved or recent search.
     *
     * @param list<string> $conditions AQL conditions
     *
     * @return array{query: string, conditions: list<array{id: string, query: string, inversed: bool, disabled: bool}>, sortBy: list<array{a: string, w: int, g: bool}>}
     */
    public static function search(string $query, array $conditions = [], bool $sorted = false): array
    {
        $rows = [];
        foreach ($conditions as $i => $condition) {
            $rows[] = ['id' => 'c'.($i + 1), 'query' => $condition, 'inversed' => 2 === $i, 'disabled' => false];
        }

        return [
            'query' => $query,
            'conditions' => $rows,
            'sortBy' => $sorted ? [['a' => '@createdAt', 'w' => 1, 'g' => false]] : [],
        ];
    }

    /**
     * @param array{query: string, conditions: list<array{query: string, inversed: bool, disabled: bool}>} $search
     */
    public static function searchHash(array $search): string
    {
        return sha1(json_encode([
            'query' => trim($search['query']),
            'conditions' => array_map(static fn (array $condition): array => [
                'query' => $condition['query'],
                'inversed' => $condition['inversed'],
                'disabled' => $condition['disabled'],
            ], $search['conditions']),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
