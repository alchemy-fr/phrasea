<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Model\Output\ApiMetaWrapperOutput;
use App\Api\Traits\ParameterValuesTrait;
use App\Elasticsearch\Exception\MissingSearchIndexException;
use App\Elasticsearch\NoWorkspaceAllowedException;
use App\Elasticsearch\SearchDebugMeta;
use App\Elasticsearch\SuggestionSearch;
use Psr\Log\LoggerInterface;

/**
 * The most frequent attribute values among the assets the user can see (see SuggestionSearch::popular()).
 *
 * @implements ProviderInterface<ApiMetaWrapperOutput>
 */
class PopularTermsCollectionProvider implements ProviderInterface
{
    use ParameterValuesTrait;
    use SecurityAwareTrait;

    public function __construct(
        private readonly SuggestionSearch $suggestionSearch,
        private readonly LoggerInterface $logger,
        private readonly SearchDebugMeta $searchDebugMeta,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $user = $this->getUser();
        $userId = $user?->getId();
        $groupIds = $user?->getGroups() ?? [];

        try {
            [$result, $queryJson, $timings] = $this->suggestionSearch->popular($userId, $groupIds, self::getParameterValues($operation));
        } catch (NoWorkspaceAllowedException) {
            return [];
        } catch (MissingSearchIndexException $e) {
            $this->logger->error($e->getMessage(), ['exception' => $e]);

            return [];
        }

        $response = new ApiMetaWrapperOutput(new PagerFantaApiPlatformPaginator($result));
        $this->searchDebugMeta->apply($response, $queryJson, $timings);

        return $response;
    }
}
