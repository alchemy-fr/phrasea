<?php

declare(strict_types=1);

namespace App\Serializer\Normalizer;

use App\Entity\SubDefinition;

/**
 * @extends AbstractRouterNormalizer<SubDefinition>
 */
class SubDefinitionNormalizer extends AbstractRouterNormalizer
{
    public function normalize(object $object, array &$context = []): void
    {
        // None without the details of the publication or downloads disabled
        $object->setDownloadUrl($this->generateSubDefinitionDownloadUrl($object));

        if ($this->getDownloadMode($object->getAsset()->getPublication())->exposesFiles()) {
            $object->setUrl($this->generateSubDefinitionUrl($object));
        }
    }

    public function support(mixed $object): bool
    {
        return $object instanceof SubDefinition;
    }
}
