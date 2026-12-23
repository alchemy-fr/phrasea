<?php

declare(strict_types=1);

namespace App\Consumer\Handler;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Consumer\TargetDeliveryException;
use App\Consumer\TargetDeliveryReporter;
use App\Consumer\TargetPrivateOrigins;
use App\Entity\Asset;
use App\Entity\AssetRepository;
use App\Entity\Commit;
use App\Entity\CommitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends a commit to the URL of its target.
 *
 * Only an error the target may not repeat fails the message, for the worker to send it again: an answer refusing the
 * commit is recorded instead (see TargetDeliveryReporter), and the commit waits for the target to be fixed.
 */
#[AsMessageHandler]
final readonly class AssetConsumerNotifyHandler
{
    final public const string DEFAULT_AUTHORIZATION_SCHEME = 'ApiKey';
    private const int MAX_DURATION = 60;

    public function __construct(
        private HttpClientInterface $client,
        private EntityManagerInterface $em,
        private string $uploaderUrl,
        private TargetPrivateOrigins $privateOrigins,
        private TargetDeliveryReporter $deliveryReporter,
    ) {
    }

    public function __invoke(AssetConsumerNotify $message, int $retryCount = 0): void
    {
        $id = $message->getId();
        $commit = DoctrineUtil::findStrict($this->em, Commit::class, $id);
        if ($commit->isAcknowledged()) {
            return;
        }

        $target = $commit->getTarget();
        $authorizationKey = $target->getAuthorizationKey();
        $url = $target->getTargetUrl();

        if (empty($url) || 'avoid' === $authorizationKey) {
            return;
        }

        if (!$target->isEnabled()) {
            // Sent once the target is enabled again
            /** @var CommitRepository $commitRepository */
            $commitRepository = $this->em->getRepository(Commit::class);
            $commitRepository->setNotifyDispatchedAt($commit->getId(), null);

            return;
        }

        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);
        // Read from the database: a commit stored in this process lists none of its files
        $assets = $assetRepository->getCommitAssetIds($commit->getId());
        if (empty($assets)) {
            throw new \RuntimeException('There is no asset');
        }

        $arr = [
            'assets' => $assets,
            'publisher' => $commit->getUserId(),
            'commit_id' => $commit->getId(),
            'token' => $commit->getToken(),
            'base_url' => $this->uploaderUrl,
        ];

        $options = [
            'headers' => [
                'Authorization' => ($target->getAuthorizationScheme() ?? self::DEFAULT_AUTHORIZATION_SCHEME).' '.$authorizationKey,
            ],
            'json' => $arr,
            'max_duration' => self::MAX_DURATION,
        ];

        if ($this->privateOrigins->isAllowed($url)) {
            $client = $this->client;
            // A redirection would leave the trusted origin unchecked
            $options['max_redirects'] = 0;
        } else {
            // Checks the redirections too
            $client = new NoPrivateNetworkHttpClient($this->client);
        }

        try {
            $client->request('POST', $url, $options)->getContent();
        } catch (HttpExceptionInterface|TransportExceptionInterface $e) {
            if ($this->deliveryReporter->reportFailure($commit, $e, $retryCount)) {
                throw new TargetDeliveryException(sprintf('Target "%s" could not be notified of commit "%s"', $target->getId(), $commit->getId()), $e instanceof HttpExceptionInterface ? $e->getResponse()->getStatusCode() : null, $e);
            }

            return;
        }

        $this->deliveryReporter->reportSuccess($commit);
    }
}
