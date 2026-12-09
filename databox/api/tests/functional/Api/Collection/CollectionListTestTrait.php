<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Collection;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Util\NaturalSortKey;

/**
 * Helpers of the GET /collections tests.
 */
trait CollectionListTestTrait
{
    use CollectionTestTrait;

    private const string GROUP = KeycloakClientTestMock::GROUP_UID;

    /**
     * Created in this order, see SORTED_NAMES.
     */
    private const array NAMES = ['Lot 10', 'lot 2', 'Lot 1', 'Été 2024', 'ete 2023', 'Zèbre', 'apple', 'Äpfel', 'B', '  Beta  ', '_misc', '10 ans', '9 vies'];

    /**
     * Natural order, case and accent insensitive ("_" is between the digits and the letters).
     */
    private const array SORTED_NAMES = ['9 vies', '10 ans', '_misc', 'Äpfel', 'apple', 'B', '  Beta  ', 'ete 2023', 'Été 2024', 'Lot 1', 'lot 2', 'Lot 10', 'Zèbre'];

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     *
     * @return list<array<string, mixed>>
     */
    private function list(string $userId, array $query, array $headers = []): array
    {
        $response = $this->request('GET', '/collections', $userId, [
            'query' => $query,
            'headers' => $headers,
        ]);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray()['member'];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string> sorted names
     */
    private function listNames(string $userId, array $query): array
    {
        $response = $this->request('GET', '/collections', $userId, [
            'query' => $query,
        ]);
        $this->assertResponseStatusCodeSame(200);

        $names = array_column($response->toArray()['member'], 'name');
        sort($names);

        return $names;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<Collection> the collections of NAMES, in this order
     */
    private function createNamedCollections(Workspace $workspace, array $options = []): array
    {
        return array_map(fn (string $name): Collection => $this->createCollection([
            ...$options,
            'workspace' => $workspace,
            'name' => $name,
        ]), self::NAMES);
    }

    /**
     * @return array{0: string[], 1: string[]} the sorted names of the even (shared with USER) and odd (with GROUP) NAMES
     */
    private static function splitSharedNames(): array
    {
        $odd = array_values(array_filter(self::SORTED_NAMES, static fn (string $name): bool => 1 === array_search($name, self::NAMES, true) % 2));

        return [array_values(array_diff(self::SORTED_NAMES, $odd)), $odd];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $options
     *
     * @return list<string> names, in the order of the response
     */
    private function listOrderedNames(string $userId, array $query, array $options = []): array
    {
        $response = $this->request('GET', '/collections', $userId, [
            ...$options,
            'query' => $query,
        ]);
        $this->assertResponseStatusCodeSame(200);

        return array_column($response->toArray()['member'], 'name');
    }

    /**
     * The members in the order of CollectionSorter, CollectionSearch and the client:
     * natural order of the displayed name, then creation date, then ID.
     *
     * @param list<array<string, mixed>> $members
     *
     * @return list<array<string, mixed>>
     */
    private function sortLikeTheClient(array $members): array
    {
        $rows = array_map(fn (array $m): array => [
            $m,
            NaturalSortKey::fromString($m['displayName'] ?? $m['name'] ?? ''),
            isset($m['createdAt'])
                ? (new \DateTimeImmutable($m['createdAt']))->getTimestamp()
                : self::getEntityManager()->find(Collection::class, $m['id'])->getCreatedAt()->getTimestamp(),
        ], $members);
        usort($rows, static fn (array $a, array $b): int => NaturalSortKey::compare($a[1], $b[1])
            ?: $a[2] <=> $b[2]
            ?: strcmp($a[0]['id'], $b[0]['id']) <=> 0);

        return array_column($rows, 0);
    }

    /**
     * @param list<array<string, mixed>> $members
     */
    private function assertOrderedByDisplayName(array $members, string $message = ''): void
    {
        $this->assertNotEmpty($members);
        $expected = $this->sortLikeTheClient($members);
        $this->assertSame(array_column($expected, 'displayName'), array_column($members, 'displayName'), $message);
        $this->assertSame(array_column($expected, 'id'), array_column($members, 'id'), $message);
    }
}
