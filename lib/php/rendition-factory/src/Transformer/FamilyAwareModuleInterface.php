<?php

namespace Alchemy\RenditionFactory\Transformer;

use Alchemy\RenditionFactory\DTO\FamilyEnum;

/**
 * Lets the build configuration validator check, before any build, that each module
 * of a chain can take the output of the previous one.
 * Optional: a module that does not implement it ends the check of the chain.
 */
interface FamilyAwareModuleInterface
{
    /**
     * @return list<FamilyEnum>|null null when the module takes a file of any family
     */
    public static function getSupportedInputFamilies(): ?array;

    /**
     * @return FamilyEnum|null null when the family cannot be known before the build (templated option…)
     */
    public function getOutputFamily(array $options, FamilyEnum $inputFamily): ?FamilyEnum;
}
