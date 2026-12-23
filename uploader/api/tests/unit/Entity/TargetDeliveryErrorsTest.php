<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Target;
use App\Entity\TargetDeliveryError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TargetDeliveryErrorsTest extends TestCase
{
    /**
     * @param \Closure(Target): void $change
     */
    #[DataProvider('getChanges')]
    public function testTheCountOfErrorsRestartsWhenTheDeliverySettingsChange(\Closure $change, bool $reset): void
    {
        $target = self::createFailingTarget(2);

        $change($target);

        $this->assertSame($reset ? 0 : 2, $target->getDeliveryErrorCount());
    }

    /**
     * @return array<string, array{0: \Closure(Target): void, 1: bool}>
     */
    public static function getChanges(): array
    {
        return [
            'another URL' => [static fn (Target $target) => $target->setTargetUrl('https://example.com/other'), true],
            'no URL' => [static fn (Target $target) => $target->setTargetUrl(null), true],
            'another key' => [static fn (Target $target) => $target->setAuthorizationKey('other-key'), true],
            'no key' => [static fn (Target $target) => $target->setAuthorizationKey(null), true],
            'another scheme' => [static fn (Target $target) => $target->setAuthorizationScheme('OAuth'), true],
            // The admin form sets every property again, changed or not
            'same URL' => [static fn (Target $target) => $target->setTargetUrl('https://example.com/upload'), false],
            'same key' => [static fn (Target $target) => $target->setAuthorizationKey('key'), false],
            'same scheme' => [static fn (Target $target) => $target->setAuthorizationScheme('ApiKey'), false],
            'another name' => [static fn (Target $target) => $target->setName('Renamed'), false],
            'another owner' => [static fn (Target $target) => $target->setOwnerId('42424242-fc1a-492b-9e76-c2e8e6979786'), false],
            'enabled while it is' => [static fn (Target $target) => $target->setEnabled(true), false],
            'disabled' => [static fn (Target $target) => $target->setEnabled(false), false],
        ];
    }

    public function testEnablingADisabledTargetRestartsTheCountOfErrors(): void
    {
        $target = self::createFailingTarget(3);
        self::setProperty($target, 'enabled', false);
        self::setProperty($target, 'disabledByErrorsAt', new \DateTimeImmutable());

        $target->setEnabled(false);
        $this->assertSame(3, $target->getDeliveryErrorCount());
        $this->assertNotNull($target->getDisabledByErrorsAt());

        $target->setEnabled(true);
        $this->assertTrue($target->isEnabled());
        $this->assertSame(0, $target->getDeliveryErrorCount());
        $this->assertNull($target->getDisabledByErrorsAt());
    }

    public function testAnEmptyOwnerIsNoOwner(): void
    {
        $target = new Target();
        $target->setOwnerId('');

        $this->assertNull($target->getOwnerId());
    }

    public function testTheAnswerOfTheTargetIsStoredAsShortValidText(): void
    {
        $error = new TargetDeliveryError(
            new Target(),
            null,
            403,
            str_repeat('é', 1200),
            "Forbidden \xff\0 ".str_repeat('é', 3000),
            false,
            1,
        );

        $this->assertSame(TargetDeliveryError::MESSAGE_MAX_LENGTH, mb_strlen($error->getMessage()));
        $this->assertStringEndsWith('…', $error->getMessage());
        $this->assertSame(TargetDeliveryError::RESPONSE_BODY_MAX_LENGTH, mb_strlen((string) $error->getResponseBody()));
        $this->assertTrue(mb_check_encoding((string) $error->getResponseBody(), 'UTF-8'));
        $this->assertStringNotContainsString("\0", (string) $error->getResponseBody());
        $this->assertStringStartsWith('Forbidden ', (string) $error->getResponseBody());
    }

    public function testAnEmptyAnswerIsNotStored(): void
    {
        $error = new TargetDeliveryError(new Target(), null, 403, 'HTTP 403 Forbidden', '', false, 1);

        $this->assertNull($error->getResponseBody());
        $this->assertSame('HTTP 403 Forbidden', $error->getMessage());
    }

    private static function createFailingTarget(int $errorCount): Target
    {
        $target = new Target();
        $target->setName('Failing');
        $target->setTargetUrl('https://example.com/upload');
        $target->setAuthorizationKey('key');
        $target->setAuthorizationScheme('ApiKey');
        self::setProperty($target, 'deliveryErrorCount', $errorCount);

        return $target;
    }

    private static function setProperty(Target $target, string $property, mixed $value): void
    {
        new \ReflectionProperty(Target::class, $property)->setValue($target, $value);
    }
}
