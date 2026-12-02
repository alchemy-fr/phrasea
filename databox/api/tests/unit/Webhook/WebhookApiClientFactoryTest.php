<?php

declare(strict_types=1);

namespace App\Tests\Unit\Webhook;

use Alchemy\WebhookBundle\Webhook\WebhookApiClientFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

class WebhookApiClientFactoryTest extends TestCase
{
    public function testAnAllowedPrivateOriginDoesNotOpenTheOthers(): void
    {
        $factory = new WebhookApiClientFactory(new MockHttpClient(), 'https://hooks.internal, http://10.0.0.2:8080');

        $this->assertTrue($factory->isPrivateOriginAllowed('https://HOOKS.internal:443/x'));
        $this->assertTrue($factory->isPrivateOriginAllowed('http://10.0.0.2:8080/x'));
        $this->assertFalse($factory->isPrivateOriginAllowed('http://hooks.internal/x'));
        $this->assertFalse($factory->isPrivateOriginAllowed('https://hooks.internal@10.0.0.1/x'));
        $this->assertFalse($factory->isPrivateOriginAllowed('http://10.0.0.2/x'));
    }
}
