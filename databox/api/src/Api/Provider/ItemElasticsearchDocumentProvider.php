<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Api\Model\Output\ESDocumentStateOutput;
use App\Api\Traits\ItemProviderAwareTrait;
use App\Elasticsearch\ESDocumentStateManager;
use App\Security\Voter\AbstractVoter;

/**
 * @implements ProviderInterface<ESDocumentStateOutput>
 */
final class ItemElasticsearchDocumentProvider implements ProviderInterface
{
    use SecurityAwareTrait;
    use ItemProviderAwareTrait;

    public function __construct(
        private readonly ESDocumentStateManager $esDocumentStateManager,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?object
    {
        $item = $this->itemProvider->provide($operation, $uriVariables, $context);
        $this->denyAccessUnlessGranted(AbstractVoter::READ, $item);
        $this->denyAccessUnlessGranted(JwtUser::ROLE_TECH);

        if ($item) {
            return $this->esDocumentStateManager->getObjectState($item);
        }

        return null;
    }
}
