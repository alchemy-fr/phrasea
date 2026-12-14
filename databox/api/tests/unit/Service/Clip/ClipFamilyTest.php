<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Clip;

use Alchemy\RenditionFactory\DTO\FamilyEnum;
use App\Service\Clip\ClipFamily;
use PHPUnit\Framework\TestCase;

class ClipFamilyTest extends TestCase
{
    public function testInDesignFilesCannotBeClipped(): void
    {
        $this->assertSame(FamilyEnum::Unknown, ClipFamily::fromMimeType('application/x-indesign'));
        $this->assertFalse(ClipFamily::acceptsCrop('application/x-indesign'));
    }

    public function testImagesTypedAsApplicationCanBeCropped(): void
    {
        $this->assertTrue(ClipFamily::acceptsCrop('application/ico'));
        $this->assertTrue(ClipFamily::acceptsTimeRange('application/vnd.rn-realmedia'));
    }
}
