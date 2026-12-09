<?php

declare(strict_types=1);

namespace App\Tests\Functional\Rendition\Phraseanet;

use App\Integration\IntegrationPrivateOrigins;
use App\Integration\Phraseanet\PhraseanetApiClientFactory;
use Symfony\Component\HttpClient\MockHttpClient;

class PhraseanetApiClientFactoryMock extends PhraseanetApiClientFactory
{
    private readonly MockHttpClient $mockClient;

    public function __construct()
    {
        $this->mockClient = new MockHttpClient();

        parent::__construct($this->mockClient, new IntegrationPrivateOrigins(null, 'https://foo.bar', null));
    }

    public function getMock(): MockHttpClient
    {
        return $this->mockClient;
    }
}
