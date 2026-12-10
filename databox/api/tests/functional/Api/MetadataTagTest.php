<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Tests\Functional\AbstractDataboxTestCase;

/**
 * The exiftool dictionary (/metadata-tags) suggests the namespaces and the tags of
 * every namespace by their name, then the tags of a namespace once the query
 * contains a colon.
 */
class MetadataTagTest extends AbstractDataboxTestCase
{
    public function testAnonymousIsDenied(): void
    {
        static::createClient()->request('GET', '/metadata-tags');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testNamespacesArePrefixMatchedFirst(): void
    {
        $members = $this->search('ipt');

        $this->assertNotEmpty($members);
        $this->assertSame('IPTC', $members[0]['id']);
        $this->assertSame('IPTC', $members[0]['namespace']);
        $this->assertNull($members[0]['name'] ?? null);

        $namespaces = array_filter($members, fn (array $member): bool => null === ($member['name'] ?? null));
        $this->assertTrue(array_is_list($namespaces), 'the namespaces come before the tags');
        foreach ($namespaces as $namespace) {
            $this->assertStringNotContainsString(':', $namespace['id']);
            $this->assertStringContainsStringIgnoringCase('ipt', $namespace['id']);
        }
        foreach (array_slice($members, count($namespaces)) as $tag) {
            $this->assertStringContainsStringIgnoringCase('ipt', $tag['name']);
        }
    }

    public function testTagNameIsSearchedInEveryNamespace(): void
    {
        $members = $this->search('title');

        $this->assertNotEmpty($members);
        $this->assertLessThanOrEqual(50, count($members));
        $ids = array_column($members, 'id');
        $this->assertContains('XMP-dc:Title', $ids);
        $this->assertGreaterThan(1, count(array_unique(array_column($members, 'namespace'))));

        $namespaces = array_filter($members, fn (array $member): bool => null === ($member['name'] ?? null));
        $this->assertTrue(array_is_list($namespaces), 'the namespaces come before the tags');
        foreach ($namespaces as $namespace) {
            $this->assertStringContainsStringIgnoringCase('title', $namespace['id']);
        }
        $tags = array_slice($members, count($namespaces));
        foreach ($tags as $tag) {
            $this->assertStringContainsStringIgnoringCase('title', $tag['name']);
            $this->assertSame($tag['namespace'].':'.$tag['name'], $tag['id']);
        }

        $title = $members[array_search('XMP-dc:Title', $ids, true)];
        $this->assertSame('XMP-dc', $title['namespace']);
        $this->assertSame('Title', $title['name']);
        $this->assertTrue($title['writable']);

        // Exact matches, then prefix matches, then contained ones
        $ranks = array_map(fn (array $member): int => match (true) {
            0 === strcasecmp($member['name'], 'title') => 0,
            0 === stripos($member['name'], 'title') => 1,
            default => 2,
        }, $tags);
        $sorted = $ranks;
        sort($sorted);
        $this->assertSame($sorted, $ranks);
        $this->assertSame(0, $ranks[0]);
    }

    public function testTagsAreNotSearchedWithASingleCharacter(): void
    {
        $members = $this->search('t');

        $this->assertNotEmpty($members);
        foreach ($members as $member) {
            $this->assertNull($member['name'] ?? null);
        }
    }

    public function testTagsOfNamespace(): void
    {
        $members = $this->search('iptc:key');

        $ids = array_column($members, 'id');
        $this->assertContains('IPTC:Keywords', $ids);
        foreach ($ids as $id) {
            $this->assertStringStartsWith('IPTC:', $id);
        }

        $keywords = $members[array_search('IPTC:Keywords', $ids, true)];
        $this->assertSame('IPTC', $keywords['namespace']);
        $this->assertSame('Keywords', $keywords['name']);
        $this->assertTrue($keywords['writable']);
        $this->assertTrue($keywords['multi']);
    }

    public function testUnknownNamespaceReturnsNothing(): void
    {
        $this->assertSame([], $this->search('NotANamespace:'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function search(string $query): array
    {
        $response = static::createClient()->request('GET', '/metadata-tags', [
            'query' => ['query' => $query],
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);
        $this->assertResponseIsSuccessful();

        return $response->toArray()['member'];
    }
}
