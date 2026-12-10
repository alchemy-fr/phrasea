<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Action;

use Alchemy\AuthBundle\Repository\GroupRepositoryInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\NotifierBundle\Manager\NotifierManager;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Action\EmailReportAction;
use App\Service\Asset\Attribute\AssetNameResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * The validation of the configuration; the reports are tested in the functional suite.
 */
final class EmailReportActionTest extends TestCase
{
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function validate(array $config): array
    {
        $action = new EmailReportAction(
            new \ReflectionClass(NotifierManager::class)->newInstanceWithoutConstructor(),
            $this->createStub(GroupRepositoryInterface::class),
            new \ReflectionClass(AssetNameResolver::class)->newInstanceWithoutConstructor(),
            Validation::createValidator(),
        );

        return $action->validateConfig($config);
    }

    public function testValidateConfig(): void
    {
        $this->assertSame([
            'users' => [self::OTHER],
            'groups' => [KeycloakClientTestMock::GROUP_UID],
            'emails' => ['John@example.com'],
            'sendWhenEmpty' => false,
            'maxListed' => EmailReportAction::DEFAULT_MAX_LISTED,
            'subject' => null,
        ], $this->validate([
            'users' => [self::OTHER, self::OTHER],
            'groups' => [KeycloakClientTestMock::GROUP_UID],
            'emails' => [' John@example.com ', 'john@example.com'],
            'subject' => '  ',
        ]));

        $this->assertSame([
            'users' => [],
            'groups' => [],
            'emails' => ['a@example.com'],
            'sendWhenEmpty' => true,
            'maxListed' => 200,
            'subject' => 'New photos',
        ], $this->validate([
            'emails' => ['a@example.com'],
            'sendWhenEmpty' => true,
            'maxListed' => 200,
            'subject' => ' New photos ',
        ]));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidConfigs(): array
    {
        $tooMany = [];
        for ($i = 0; $i <= EmailReportAction::MAX_RECIPIENTS; ++$i) {
            $tooMany[] = sprintf('user%d@example.com', $i);
        }

        return [
            'no recipient' => [[], 'recipients'],
            'empty lists' => [['users' => [], 'groups' => [], 'emails' => []], 'recipients'],
            'too many recipients' => [['emails' => $tooMany], 'recipients'],
            'invalid email' => [['emails' => ['not an email']], 'emails'],
            'emails not a list' => [['emails' => 'a@example.com'], 'emails'],
            'maxListed too high' => [['emails' => ['a@example.com'], 'maxListed' => 201], 'maxListed'],
            'maxListed too low' => [['emails' => ['a@example.com'], 'maxListed' => 0], 'maxListed'],
            'sendWhenEmpty not a boolean' => [['emails' => ['a@example.com'], 'sendWhenEmpty' => 'yes'], 'sendWhenEmpty'],
            'subject too long' => [['emails' => ['a@example.com'], 'subject' => str_repeat('a', 256)], 'subject'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('getInvalidConfigs')]
    public function testInvalidConfig(array $config, string $path): void
    {
        try {
            $this->validate($config);
            $this->fail('A validation error was expected');
        } catch (ValidationException $e) {
            $this->assertSame($path, $e->getConstraintViolationList()->get(0)->getPropertyPath());
        }
    }
}
