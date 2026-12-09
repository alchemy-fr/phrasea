<?php

namespace App\Model;

final readonly class UserData implements \JsonSerializable
{
    /**
     * @param list<string>      $groupsId
     * @param list<string>|null $roles
     * @param list<string>|null $scopes
     */
    public function __construct(
        public string $id,
        public array $groupsId,
        public ?array $roles = [],
        public ?array $scopes = [],
    ) {
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /**
     * @return array{id: string, groupsId: list<string>, roles: list<string>|null, scopes: list<string>|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'groupsId' => $this->groupsId,
            'roles' => $this->roles,
            'scopes' => $this->scopes,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['id'],
            (array) ($data['groupsId'] ?? []),
            (array) ($data['roles'] ?? []),
            (array) ($data['scopes'] ?? []),
        );
    }
}
