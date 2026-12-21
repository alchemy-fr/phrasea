<?php

declare(strict_types=1);

namespace App\Tests\Functional\AttributeVersion;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeVersion;
use App\Entity\Core\Workspace;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Users: USER is a member of the default workspace and owns its assets, OTHER is a member
 * that can only read them (the assets are public).
 */
trait AttributeVersionTestTrait
{
    protected const string USER = KeycloakClientTestMock::USER_UID;
    protected const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    protected function createScene(): Workspace
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $this->addUserOnWorkspace(self::USER, $workspace->getId());
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());

        return $workspace;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function createUserAsset(array $options = []): Asset
    {
        return $this->createAsset(array_merge(['ownerId' => self::USER, 'public' => true], $options));
    }

    /**
     * @param array<mixed>|null    $json
     * @param array<string, mixed> $options
     */
    protected function api(string $method, string $uri, ?string $userId = self::USER, ?array $json = null, array $options = []): ResponseInterface
    {
        self::getEntityManager()->clear();
        $options['headers'] ??= [];
        if (null !== $userId) {
            $options['headers']['Authorization'] = 'Bearer '.KeycloakClientTestMock::getJwtFor($userId);
        }
        if ('PATCH' === $method) {
            $options['headers']['Content-Type'] ??= 'application/merge-patch+json';
        }
        if (null !== $json) {
            $options['json'] = $json;
        }

        return static::createClient()->request($method, $uri, $options);
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    protected function batch(Asset $asset, array $actions, string $userId = self::USER): ResponseInterface
    {
        $response = $this->api('POST', '/assets/'.$asset->getId().'/attributes', $userId, ['actions' => $actions]);
        $this->assertResponseIsSuccessful();

        return $response;
    }

    /**
     * @param Asset[]                    $assets
     * @param list<array<string, mixed>> $actions
     */
    protected function batchOnAssets(Workspace $workspace, array $assets, array $actions): void
    {
        $this->api('POST', '/attributes/batch-update', self::USER, [
            'workspaceId' => $workspace->getId(),
            'assets' => array_map(static fn (Asset $asset): string => $asset->getId(), $assets),
            'actions' => $actions,
        ]);
        $this->assertResponseIsSuccessful();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    protected function restore(array $input, string $userId = self::USER, int $expectedStatus = 200): array
    {
        $response = $this->api('POST', '/attribute-versions/restore', $userId, $input);
        $this->assertResponseStatusCodeSame($expectedStatus);

        return $response->toArray(false);
    }

    /**
     * @return list<AttributeVersion> the oldest first
     */
    protected function findVersions(Asset $asset, ?AttributeDefinition $definition = null): array
    {
        $criteria = ['asset' => $asset->getId()];
        if (null !== $definition) {
            $criteria['definition'] = $definition->getId();
        }

        $em = self::getEntityManager();
        $em->clear();

        return $em->getRepository(AttributeVersion::class)->findBy($criteria, ['sequence' => 'ASC']);
    }

    protected function purgeVersions(): void
    {
        self::getEntityManager()->createQueryBuilder()
            ->delete(AttributeVersion::class, 'v')
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<string> the valid values of a definition of an asset, sorted
     */
    protected function getValues(Asset $asset, AttributeDefinition $definition, ?string $locale = null): array
    {
        $em = self::getEntityManager();
        $em->clear();
        $attributes = $em->getRepository(Attribute::class)->findBy([
            'asset' => $asset->getId(),
            'definition' => $definition->getId(),
            'locale' => $locale,
            'status' => Attribute::STATUS_VALID,
        ]);
        $values = array_map(static fn (Attribute $attribute): string => (string) $attribute->getValue(), $attributes);
        sort($values);

        return $values;
    }

    protected function findAttribute(Asset $asset, AttributeDefinition $definition, ?string $value = null): Attribute
    {
        $em = self::getEntityManager();
        $criteria = ['asset' => $asset->getId(), 'definition' => $definition->getId()];
        if (null !== $value) {
            $criteria['value'] = $value;
        }

        return $em->getRepository(Attribute::class)->findOneBy($criteria) ?? throw new \LogicException('Attribute not found');
    }

    /**
     * A date strictly between the versions recorded before and after it.
     */
    protected static function pause(): \DateTimeImmutable
    {
        usleep(2000);
        $date = new \DateTimeImmutable();
        usleep(2000);

        return $date;
    }

    protected static function formatDate(\DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d\TH:i:s.uP');
    }
}
