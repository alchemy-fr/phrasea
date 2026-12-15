<?php

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class DoctrineUtilTest extends TestCase
{
    private const string VALID = '0193a8b2-6c1d-7e2f-9a3b-4c5d6e7f8091';

    public function testFindReferenceReturnsTheEntity(): void
    {
        $entity = new \stdClass();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('find')->with(\stdClass::class, self::VALID)->willReturn($entity);

        $this->assertSame($entity, DoctrineUtil::findReference($em, \stdClass::class, self::VALID, 'targetId'));
    }

    public function testFindReferenceRejectsAnUnknownId(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('find')->willReturn(null);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('targetId "'.self::VALID.'" not found');
        DoctrineUtil::findReference($em, \stdClass::class, self::VALID, 'targetId');
    }

    public function testFindReferenceRejectsAMalformedIdWithoutQuerying(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('find');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Invalid "targetId"');
        DoctrineUtil::findReference($em, \stdClass::class, 'not-a-uuid', 'targetId');
    }
}
