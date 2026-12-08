<?php

declare(strict_types=1);

namespace App\Integration\Phrasea;

use App\Border\UploaderOrigins;
use App\Integration\IntegrationPrivateOrigins;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Checks that the base URL of an integration is the API of the expected Phrasea application,
 * from the "app" its public GET /_health/version answers.
 *
 * An API that cannot be reached (network error, private network refused, 5xx) is not checked:
 * it may be down for a while, or only reachable by the workers. Any other answer that does not
 * name the expected application is refused, a Phrasea API older than the "app" field included.
 */
final readonly class PhraseaApiIdentifier
{
    public const string UPLOADER = 'uploader';
    public const string EXPOSE = 'expose';

    private const array APP_NAMES = [
        'databox' => 'Databox',
        self::UPLOADER => 'Uploader',
        self::EXPOSE => 'Expose',
    ];

    public function __construct(
        private HttpClientInterface $client,
        private UploaderOrigins $uploaderOrigins,
        private IntegrationPrivateOrigins $privateOrigins,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Only the Uploader of this instance may be reached on the private network, as by UploaderClient.
     *
     * @throws InvalidConfigurationException
     */
    public function assertIsUploaderApi(string $baseUrl): void
    {
        $client = $this->uploaderOrigins->isUploaderApi($baseUrl) ? $this->client : new NoPrivateNetworkHttpClient($this->client);

        $this->assertIsApp($baseUrl, self::UPLOADER, $client);
    }

    /**
     * @throws InvalidConfigurationException
     */
    public function assertIsExposeApi(string $baseUrl): void
    {
        $this->assertIsApp($baseUrl, self::EXPOSE, $this->privateOrigins->getClient($this->client, $baseUrl));
    }

    /**
     * $client is already kept away from the private network when $baseUrl may not reach it.
     *
     * @throws InvalidConfigurationException on the "baseUrl" option
     */
    public function assertIsApp(string $baseUrl, string $expectedApp, HttpClientInterface $client): void
    {
        if ('' === $baseUrl) {
            return;
        }

        $url = rtrim($baseUrl, '/').'/_health/version';

        try {
            // No credential is ever sent: the URL is not trusted yet
            $response = $client->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => 5,
                'max_duration' => 10,
                'max_redirects' => 3,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 500) {
                $this->logger->warning('The API of the integration answers {status}, its application is not checked', [
                    'url' => $url,
                    'status' => $status,
                    'expected_app' => $expectedApp,
                ]);

                return;
            }

            $content = $status >= 200 && $status < 300 ? $response->getContent(false) : '';
        } catch (TransportExceptionInterface $e) {
            $this->logger->warning('The API of the integration cannot be reached, its application is not checked: {error}', [
                'url' => $url,
                'error' => $e->getMessage(),
                'expected_app' => $expectedApp,
            ]);

            return;
        }

        $data = json_decode($content, true);
        $app = is_array($data) ? ($data['app'] ?? null) : null;
        $expectedName = self::getAppName($expectedApp);
        if (!is_string($app)) {
            $this->fail(sprintf('The URL does not answer as a Phrasea %s API (GET /_health/version): set the base URL of the %s API.', $expectedName, $expectedName));
        }

        if ($app !== $expectedApp) {
            $this->fail(sprintf('The URL answers as the %s API, not the %s API: set the base URL of the %s API.', self::getAppName($app), $expectedName, $expectedName));
        }
    }

    private function fail(string $message): never
    {
        $exception = new InvalidConfigurationException($message);
        $exception->setPath('root.baseUrl');

        throw $exception;
    }

    private static function getAppName(string $app): string
    {
        return self::APP_NAMES[$app] ?? mb_substr($app, 0, 50);
    }
}
