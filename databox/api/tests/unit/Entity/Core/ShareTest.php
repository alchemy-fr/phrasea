<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity\Core;

use App\Entity\Core\Share;
use PHPUnit\Framework\TestCase;

class ShareTest extends TestCase
{
    private const string PASSWORD = 's3cr3t!';

    public function testThePasswordIsHashedAtTheTestCost(): void
    {
        $share = new Share();
        $share->setPassword(self::PASSWORD);

        $this->assertSame(4, password_get_info($share->getPasswordHash())['options']['cost']);
        $this->assertTrue($share->isPasswordValid(self::PASSWORD));
        $this->assertFalse($share->isPasswordValid('other'));
    }

    public function testAHashOfTheDefaultCostIsAccepted(): void
    {
        $share = new Share();
        new \ReflectionProperty(Share::class, 'passwordHash')->setValue($share, password_hash(self::PASSWORD, PASSWORD_DEFAULT));

        $this->assertTrue($share->isPasswordValid(self::PASSWORD));
    }
}
