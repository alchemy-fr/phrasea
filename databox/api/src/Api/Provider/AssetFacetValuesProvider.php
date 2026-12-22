<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\JwtUser;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Traits\ParameterValuesTrait;
use App\Elasticsearch\AssetSearch;
use App\Elasticsearch\Facet\FacetValueResult;
use App\Elasticsearch\NoWorkspaceAllowedException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @implements ProviderInterface<JsonResponse>
 */
final readonly class AssetFacetValuesProvider implements ProviderInterface
{
    use ParameterValuesTrait;

    public function __construct(
        private AssetSearch $assetSearch,
        private Security $security,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $user = $this->security->getUser();
        $userId = $user instanceof JwtUser ? $user->getId() : null;
        $groupIds = $user instanceof JwtUser ? $user->getGroups() : [];

        $options = self::getParameterValues($operation);
        $facet = $options['facet'] ?? null;
        $search = $options['search'] ?? null;
        unset($options['facet'], $options['search']);

        try {
            $result = $this->assetSearch->facetValues(
                $userId,
                $groupIds,
                is_string($facet) ? $facet : '',
                is_string($search) ? $search : '',
                $options,
            );
        } catch (NoWorkspaceAllowedException) {
            $result = new FacetValueResult();
        }

        return new JsonResponse($result);
    }
}
