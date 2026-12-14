<?php

declare(strict_types=1);

namespace Alchemy\RenditionFactoryBundle;

use Alchemy\RenditionFactory\FileFamilyGuesser;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class AlchemyRenditionFactoryBundle extends Bundle
{
    public function boot(): void
    {
        FileFamilyGuesser::setDefault($this->container->get(FileFamilyGuesser::class));
    }
}
