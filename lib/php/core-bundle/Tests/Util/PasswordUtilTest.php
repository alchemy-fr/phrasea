<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\Util;

use Alchemy\CoreBundle\Util\PasswordUtil;
use PHPUnit\Framework\TestCase;

class PasswordUtilTest extends TestCase
{
    private const string PASSWORD = 's3cr3t!';

    private mixed $server;
    private mixed $env;
    private string|false $putenv;

    protected function setUp(): void
    {
        $this->server = $_SERVER[PasswordUtil::COST_ENV] ?? null;
        $this->env = $_ENV[PasswordUtil::COST_ENV] ?? null;
        $this->putenv = getenv(PasswordUtil::COST_ENV);
        self::setCost(null);
    }

    protected function tearDown(): void
    {
        self::setCost(null);
        if (null !== $this->server) {
            $_SERVER[PasswordUtil::COST_ENV] = $this->server;
        }
        if (null !== $this->env) {
            $_ENV[PasswordUtil::COST_ENV] = $this->env;
        }
        if (false !== $this->putenv) {
            putenv(PasswordUtil::COST_ENV.'='.$this->putenv);
        }
    }

    private static function setCost(?string $cost): void
    {
        unset($_SERVER[PasswordUtil::COST_ENV], $_ENV[PasswordUtil::COST_ENV]);
        putenv(PasswordUtil::COST_ENV);
        if (null !== $cost) {
            $_SERVER[PasswordUtil::COST_ENV] = $cost;
        }
    }

    public function testThePhpDefaultIsUsedWithoutCost(): void
    {
        $hash = PasswordUtil::hash(self::PASSWORD);

        $this->assertTrue(password_verify(self::PASSWORD, $hash));
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
    }

    public function testTheCostIsReadFromTheEnvironment(): void
    {
        self::setCost('4');
        $hash = PasswordUtil::hash(self::PASSWORD);

        $this->assertSame(4, password_get_info($hash)['options']['cost']);
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
    }
}
