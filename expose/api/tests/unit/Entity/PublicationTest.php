<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Publication;
use PHPUnit\Framework\TestCase;

class PublicationTest extends TestCase
{
    public function testAHiddenAncestorHidesItsDescendants(): void
    {
        $root = $this->createPublication();
        $parent = $this->createPublication($root);
        $child = $this->createPublication($parent);
        $this->assertTrue($child->isVisible());

        $root->getConfig()->setEnabled(false);
        $this->assertFalse($child->isVisible());

        $root->getConfig()->setEnabled(true);
        $root->getConfig()->setExpiresAt(new \DateTimeImmutable('-1 hour'));
        $this->assertFalse($child->isVisible());

        $root->getConfig()->setExpiresAt(null);
        $parent->getConfig()->setBeginsAt(new \DateTimeImmutable('+1 hour'));
        $this->assertFalse($child->isVisible());
        $this->assertTrue($root->isVisible());
    }

    public function testVisibleUntilTheEarliestExpirationOfItsAncestors(): void
    {
        $root = $this->createPublication();
        $parent = $this->createPublication($root);
        $child = $this->createPublication($parent);
        $visibleUntil = $child->getVisibleUntil();
        $this->assertNull($visibleUntil);

        $rootExpiration = new \DateTimeImmutable('+2 hours');
        $root->getConfig()->setExpiresAt($rootExpiration);
        $visibleUntil = $child->getVisibleUntil();
        $this->assertSame($rootExpiration, $visibleUntil);

        $childExpiration = new \DateTimeImmutable('+3 hours');
        $child->getConfig()->setExpiresAt($childExpiration);
        $visibleUntil = $child->getVisibleUntil();
        $this->assertSame($rootExpiration, $visibleUntil);

        $parentExpiration = new \DateTimeImmutable('+1 hour');
        $parent->getConfig()->setExpiresAt($parentExpiration);
        $visibleUntil = $child->getVisibleUntil();
        $this->assertSame($parentExpiration, $visibleUntil);
    }

    public function testThePublicationOfAProtectedAncestorIsNotPublic(): void
    {
        $root = $this->createPublication();
        $child = $this->createPublication($root);
        $this->assertTrue($child->isPublic());

        $root->getConfig()->setPassword('s3cr3t');
        $this->assertFalse($child->isPublic());
    }

    private function createPublication(?Publication $parent = null): Publication
    {
        $publication = new Publication();
        $publication->getConfig()->setEnabled(true);
        $parent?->addChild($publication);

        return $publication;
    }
}
