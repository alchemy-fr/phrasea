<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\JwtUser;
use ApiPlatform\Metadata\Operation;
use App\Api\Model\Output\ApiMetaWrapperOutput;
use App\Api\Traits\ParameterValuesTrait;
use App\Elasticsearch\AssetSearch;
use App\Elasticsearch\NoWorkspaceAllowedException;
use App\Elasticsearch\SearchDebugMeta;
use App\Service\Asset\AssetListPreloader;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class AssetCollectionProvider extends AbstractCollectionProvider
{
    use ParameterValuesTrait;

    public const string PROFILE_PARAMETER = 'profile';

    public function __construct(
        private readonly AssetSearch $assetSearch,
        private readonly Security $security,
        private readonly AssetListPreloader $assetListPreloader,
        private readonly SearchDebugMeta $searchDebugMeta,
    ) {
    }

    protected function provideCollection(Operation $operation, array $uriVariables = [], array $context = []): array|object
    {
        $user = $this->security->getUser();
        $userId = $user instanceof JwtUser ? $user->getId() : null;
        $groupIds = $user instanceof JwtUser ? $user->getGroups() : [];

        $profile = (bool) self::getParameterValue($operation, self::PROFILE_PARAMETER, false);
        if ($profile && !$this->searchDebugMeta->isAllowed()) {
            throw new AccessDeniedHttpException('Profiling a search is reserved to technical users');
        }

        $options = self::getParameterValues($operation);
        unset($options[self::PROFILE_PARAMETER]);
        // Deprecated default: from 6.0, the facets are only computed with facets=true
        $options['facets'] ??= true;

        try {
            [$result, $facets, $queryJson, $timings, $scores] = $this->assetSearch->search($userId, $groupIds, $options, $profile);
        } catch (NoWorkspaceAllowedException) {
            return [];
        }

        $this->assetListPreloader->preload($result->getCurrentPageResults());

        $response = new ApiMetaWrapperOutput(new PagerFantaApiPlatformPaginator($result));
        if (null !== $facets) {
            $response->setMeta('facets', $facets);
        }
        if (null !== $scores) {
            $response->setMeta('scores', $scores);
        }
        $this->searchDebugMeta->apply($response, $queryJson, $timings);

        return $response;
    }
}
