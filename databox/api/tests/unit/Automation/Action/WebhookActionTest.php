<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Action;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Action\WebhookAction;
use App\Security\ClientUrlHelper;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\Attribute\AttributesResolver;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The validation of the configuration; the calls are tested in the functional suite.
 */
final class WebhookActionTest extends TestCase
{
    // A public address
    private const string URL = 'https://93.184.215.14/hooks/phrasea';

    private function createAction(string $kernelEnv = 'test'): WebhookAction
    {
        return new WebhookAction(
            new MockHttpClient(),
            new ClientUrlHelper('https://databox.test'),
            new \ReflectionClass(AssetNameResolver::class)->newInstanceWithoutConstructor(),
            $this->createStub(AttributesResolver::class),
            AttributeTypeRegistryTestFactory::create(),
            $kernelEnv,
        );
    }

    public function testUrlValidationRefusesPrivateHosts(): void
    {
        $action = $this->createAction();

        foreach ([
            'ftp://93.184.215.14/hook',
            'file:///etc/passwd',
            '/relative/hook',
            'http://localhost/hook',
            'http://api.localhost:8080/hook',
            'http://127.0.0.1/hook',
            'http://10.1.2.3/hook',
            'http://192.168.1.10/hook',
            'http://169.254.169.254/latest/meta-data',
            'http://[::1]/hook',
        ] as $url) {
            try {
                $action->validateConfig(['url' => $url]);
                $this->fail(sprintf('Expected a validation error for "%s"', $url));
            } catch (ValidationException $e) {
                $this->assertSame('url', $e->getConstraintViolationList()->get(0)->getPropertyPath(), $url);
            }
        }

        // Allowed in the dev environment only
        $this->assertSame('http://127.0.0.1/hook', $this->createAction(kernelEnv: 'dev')->validateConfig(['url' => 'http://127.0.0.1/hook'])['url']);
    }

    public function testValidation(): void
    {
        $action = $this->createAction();

        $this->assertSame([
            'url' => self::URL,
            'method' => 'POST',
            'headers' => ['X-Token' => '42'],
            'secret' => null,
            'mode' => WebhookAction::MODE_PER_BATCH,
            'includeAttributes' => false,
        ], $action->validateConfig(['url' => ' '.self::URL.' ', 'headers' => ['X-Token' => 42], 'secretSet' => true]));

        foreach ([
            'method' => ['method' => 'GET'],
            'mode' => ['mode' => 'each'],
            'includeAttributes' => ['includeAttributes' => 'yes'],
            'secret' => ['secret' => ['a']],
            'headers' => ['headers' => ['X-Phrasea-Signature' => 'forged']],
        ] as $path => $config) {
            try {
                $action->validateConfig(['url' => self::URL] + $config);
                $this->fail(sprintf('Expected a validation error for "%s"', $path));
            } catch (ValidationException $e) {
                $this->assertSame($path, $e->getConstraintViolationList()->get(0)->getPropertyPath(), $path);
            }
        }

        foreach ([['Bad Name' => 'x'], ['X-Injected' => "a\r\nHost: evil"]] as $headers) {
            try {
                $action->validateConfig(['url' => self::URL, 'headers' => $headers]);
                $this->fail('Expected a validation error');
            } catch (ValidationException $e) {
                $this->assertSame('headers', $e->getConstraintViolationList()->get(0)->getPropertyPath());
            }
        }
    }
}
