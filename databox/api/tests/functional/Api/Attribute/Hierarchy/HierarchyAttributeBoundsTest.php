<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Attribute\Hierarchy;

use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The attributes bound to depths of an entity list hierarchy accept the entities of those levels only.
 */
final class HierarchyAttributeBoundsTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;
    use GeographyHierarchyTrait;

    private Workspace $workspace;
    private Asset $asset;

    /**
     * @param array<string, bool> $multiple
     */
    private function setUpScene(array $multiple = []): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => self::USER]);
        $this->createGeography();
        $this->createGeographyDefinitions($multiple);
        $this->asset = $this->createAsset(['workspace' => $this->workspace, 'ownerId' => self::USER]);
    }

    /**
     * @param array<string, string|string[]|null> $values definition key => entity key(s)
     */
    private function set(array $values): ResponseInterface
    {
        $actions = [];
        foreach ($values as $key => $value) {
            $actions[] = [
                'action' => 'set',
                'definitionId' => $this->defs[$key]->getId(),
                'origin' => 'human',
                'value' => \is_array($value)
                    ? array_map(fn (string $k): string => $this->e[$k]->getId(), $value)
                    : (null !== $value ? $this->e[$value]->getId() : null),
            ];
        }

        return $this->api('POST', '/assets/'.$this->asset->getId().'/attributes', self::USER, [
            'actions' => $actions,
        ]);
    }

    /**
     * @return array<string, array<string, string>> definition key => entity value => origin label
     */
    private function values(): array
    {
        $em = self::getEntityManager();
        $em->clear();

        /** @var Attribute[] $attributes */
        $attributes = $em->getRepository(Attribute::class)->findBy(['asset' => $this->asset->getId()]);
        $keys = array_flip(array_map(fn ($d): string => $d->getId(), $this->defs));
        $byId = [];
        foreach ($this->e as $entity) {
            $byId[$entity->getId()] = $entity->getValue();
        }

        $values = [];
        foreach ($attributes as $attribute) {
            $values[$keys[$attribute->getDefinition()->getId()]][$byId[$attribute->getValue()]] = $attribute->getOriginLabel();
        }
        ksort($values);

        return $values;
    }

    public function testADeepValueFillsNoOtherLevel(): void
    {
        $this->setUpScene();

        $this->set(['ville' => 'paris']);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['ville' => ['Paris' => 'human']], $this->values());
    }

    public function testValueMustBeAtTheLevelOfTheAttribute(): void
    {
        $this->setUpScene();

        $this->set(['pays' => 'paris']);
        $this->assertResponseStatusCodeSame(422);

        $this->set(['arrondissement' => 'tours_none']);
        $this->assertResponseStatusCodeSame(422);
    }

    private function addLieu(?int $min, ?int $max): void
    {
        $definition = $this->createAttributeDefinition([
            'name' => 'Lieu',
            'slug' => 'lieu',
            'type' => EntityAttributeType::NAME,
            'list' => $this->geo,
            'no_flush' => true,
        ]);
        $definition->setEntityHierarchyDepthMin($min);
        $definition->setEntityHierarchyDepthMax($max);
        $this->defs['lieu'] = $definition;
        self::getEntityManager()->flush();
    }

    public function testRangeAcceptsEveryLevelBetweenItsBounds(): void
    {
        $this->setUpScene();
        $this->addLieu(2, 3);

        foreach (['france' => true, 'idf' => true, 'europe' => false, 'paris' => false] as $key => $accepted) {
            $this->set(['lieu' => $key]);
            $this->assertResponseStatusCodeSame($accepted ? 201 : 422, $key);
        }

        $accepted = $this->api('GET', '/attribute-entities', self::USER, options: ['query' => [
            'definition' => $this->defs['lieu']->getId(),
            'limit' => 50,
        ]])->toArray()['member'];
        $values = array_column($accepted, 'value');
        sort($values);
        $this->assertSame(['Belgique', 'France', 'Indre-et-Loire', 'Italie', 'Latium', 'Île-de-France'], $values);
    }

    public function testPlaceholderIsNoValueWithoutDepthBounds(): void
    {
        $this->setUpScene();
        $this->addLieu(null, null);

        $this->set(['lieu' => 'tours_none']);
        $this->assertResponseStatusCodeSame(422);
        $this->set(['lieu' => 'tours']);
        $this->assertResponseStatusCodeSame(201);

        $pickable = $this->api('GET', '/attribute-entities', self::USER, options: ['query' => [
            'definition' => $this->defs['lieu']->getId(),
            'limit' => 50,
        ]])->toArray()['member'];
        $this->assertCount(14, $pickable);
        $this->assertNotContains($this->e['tours_none']->getId(), array_column($pickable, 'id'));
    }

    public function testRangeBoundsMustBeOrdered(): void
    {
        $this->setUpScene();
        $this->addLieu(1, 3);

        $this->api('PATCH', '/attribute-definitions/'.$this->defs['lieu']->getId(), self::USER, [
            'entityHierarchyDepthMin' => 4,
        ]);
        $this->assertResponseStatusCodeSame(422);
    }
}
