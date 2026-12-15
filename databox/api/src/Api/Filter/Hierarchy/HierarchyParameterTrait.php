<?php

declare(strict_types=1);

namespace App\Api\Filter\Hierarchy;

use Alchemy\CoreBundle\Util\UuidUtil;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

trait HierarchyParameterTrait
{
    /**
     * The ID the parameter carries, given as an ID or an IRI.
     *
     * @throws BadRequestHttpException when the ID is not an UUID
     */
    private static function getId(Parameter $parameter): ?string
    {
        $value = $parameter->getValue(null);
        if (\is_array($value)) {
            $value = reset($value);
        }

        return \is_string($value) && '' !== $value ? UuidUtil::assertValid(basename($value), $parameter->getKey()) : null;
    }

    public function getOpenApiParameters(Parameter $parameter): OpenApiParameter
    {
        return new OpenApiParameter(
            name: $parameter->getKey(),
            in: 'query',
            description: $parameter->getDescription() ?? '',
            schema: $parameter->getSchema() ?? ['type' => 'string'],
        );
    }
}
