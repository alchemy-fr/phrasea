<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\ShareTokenAuthorizer;
use PHPUnit\Framework\TestCase;

class ShareTokenAuthorizerTest extends TestCase
{
    public function testHeaderParsing(): void
    {
        $this->assertSame([], ShareTokenAuthorizer::parseHeader(null));
        $this->assertSame([], ShareTokenAuthorizer::parseHeader(''));
        $this->assertSame(['a', 'b'], ShareTokenAuthorizer::parseHeader(' a ,b,,a, '.str_repeat('c', 65)));
        $this->assertCount(ShareTokenAuthorizer::MAX_TOKENS, ShareTokenAuthorizer::parseHeader(implode(',', range(1, 30))));
    }
}
