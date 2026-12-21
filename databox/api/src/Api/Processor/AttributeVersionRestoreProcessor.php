<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\Attribute\AttributeVersionRestoreInput;
use App\Attribute\Version\AttributeRestorer;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @implements ProcessorInterface<AttributeVersionRestoreInput, JsonResponse>
 */
final class AttributeVersionRestoreProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly AttributeRestorer $restorer,
    ) {
    }

    /**
     * @param AttributeVersionRestoreInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        return new JsonResponse($this->restorer->restore($data, $this->getStrictUserOrOAuthClient()));
    }
}
