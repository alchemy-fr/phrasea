<?php

declare(strict_types=1);

namespace Alchemy\TestBundle;

use Alchemy\CoreBundle\Documentation\ApiDocumentationGenerator;
use Alchemy\TestBundle\Helper\OpenApiMarkupFinder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Checks the OpenAPI document that the documentation builder reads (the `_schema.json` of the application):
 * it compiles every description and summary as MDX.
 */
abstract class OpenApiDescriptionsTestCase extends KernelTestCase
{
    public function testDescriptionsHaveNoMarkupOutsideCode(): void
    {
        self::bootKernel();

        $generator = self::getContainer()->get(ApiDocumentationGenerator::class);
        $document = json_decode($generator->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $found = OpenApiMarkupFinder::find($document);

        self::assertCount(0, $found, sprintf(
            "A `<word>` outside code in an OpenAPI description or summary: put it in backticks, the documentation builder compiles the descriptions as MDX.\n- %s",
            implode("\n- ", $found),
        ));
    }
}
