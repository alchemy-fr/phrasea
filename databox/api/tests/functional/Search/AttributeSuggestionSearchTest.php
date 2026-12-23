<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Entity\Core\Attribute;
use App\Tests\Functional\AbstractSearchTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;

/**
 * A suggestion (value waiting for a review) is not indexed: it is neither searched nor counted
 * until it is accepted.
 */
class AttributeSuggestionSearchTest extends AbstractSearchTestCase
{
    use AttributeApiTestTrait;

    public function testASuggestionIsSearchedOnceAccepted(): void
    {
        $workspace = $this->createWorkspace(['public' => true, 'ownerId' => self::ADMIN]);
        $this->addUserOnWorkspace(self::USER, $workspace->getId());
        $title = $this->createAttributeDefinition([
            'workspace' => $workspace,
            'name' => 'Ptitle',
            'slug' => 'ptitle',
            'facet_enabled' => true,
        ]);
        $asset = $this->createAsset([
            'workspace' => $workspace,
            'ownerId' => self::USER,
            'public' => true,
            'attributes' => [
                ['definition' => $title, 'value' => 'Sunset'],
                ['definition' => $title, 'value' => 'Sunrise', 'status' => Attribute::STATUS_REVIEW_PENDING, 'originVendor' => 'ai.describer'],
            ],
        ]);
        self::populateSearchIndices();
        $ids = [$asset->getId()];

        $this->assertSame([], $this->searchIds(['ids' => $ids, 'query' => 'Sunrise']));
        $this->assertSame([], $this->searchIds(['conditions' => ['ptitle = "Sunrise"']]));
        $this->assertSame($ids, $this->searchIds(['ids' => $ids, 'query' => 'Sunset']));
        $facets = $this->search(['ids' => $ids, 'facets' => 'true'])['facets'];
        $this->assertSame(['Sunset'], array_column($facets['ptitle_text_s']['buckets'], 'key'));

        $suggestion = self::getEntityManager()->getRepository(Attribute::class)->findOneBy([
            'asset' => $asset->getId(),
            'status' => Attribute::STATUS_REVIEW_PENDING,
        ]);
        $this->api('POST', '/attributes/'.$suggestion->getId().'/review', self::USER, ['decision' => 'accept']);
        $this->assertResponseIsSuccessful();
        self::populateSearchIndices();

        $this->assertSame($ids, $this->searchIds(['ids' => $ids, 'query' => 'Sunrise']));
        $this->assertSame([], $this->searchIds(['ids' => $ids, 'query' => 'Sunset']), 'The accepted suggestion replaces the value');
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function search(array $query): array
    {
        $response = $this->api('GET', '/assets', self::USER, options: ['query' => $query]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray(false);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string[]
     */
    private function searchIds(array $query): array
    {
        return array_column($this->search($query)['member'], 'id');
    }
}
