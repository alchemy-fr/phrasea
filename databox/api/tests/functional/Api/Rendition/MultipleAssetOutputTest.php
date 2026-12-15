<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Rendition;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Tests\Functional\AbstractDataboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * MultipleAssetOutput is the output DTO of POST /assets/multiple. It is an
 * API Platform resource (src/Api/Model/Output is a mapping path) without
 * operations: nothing should be served on /multiple-asset-outputs.
 */
final class MultipleAssetOutputTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    public function testGetIsNotFound(): void
    {
        $this->jsonRequest('GET', '/multiple-asset-outputs', KeycloakClientTestMock::ADMIN_UID);
        $this->assertResponseStatusCodeSame(404);

        $this->jsonRequest('GET', '/multiple-asset-outputs', null);
        $this->assertResponseStatusCodeSame(404);

        // No identifier: there is no item route
        $this->jsonRequest('GET', '/multiple-asset-outputs/f1b4b4a8-0000-4000-8000-000000000000', KeycloakClientTestMock::ADMIN_UID);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('getWriteMethods')]
    public function testWriteMethodsAreNotServed(string $method, ?array $body): void
    {
        $response = $this->jsonRequest($method, '/multiple-asset-outputs', KeycloakClientTestMock::ADMIN_UID, $body);
        $this->assertContains($response->getStatusCode(), [404, 405]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>|null}>
     */
    public static function getWriteMethods(): array
    {
        return [
            'POST' => ['POST', ['assets' => []]],
            'PUT' => ['PUT', ['assets' => []]],
            'PATCH' => ['PATCH', ['assets' => []]],
            'DELETE' => ['DELETE', null],
        ];
    }
}
