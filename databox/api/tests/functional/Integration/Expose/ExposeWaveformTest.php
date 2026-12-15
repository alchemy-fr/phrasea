<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Expose;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\CoreBundle\Pusher\PusherManager;
use App\Automation\UserContextSwitcher;
use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\FileWaveform;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\IntegrationManager;
use App\Integration\Phrasea\Expose\ExposeSynchronizer;
use App\Repository\Integration\IntegrationTokenRepository;
use App\Service\Asset\FileFetcher;
use App\Service\Waveform\Waveform;
use App\Tests\Functional\AbstractDataboxTestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The waveform of a published audio file goes with it to Expose, when already computed and
 * when the file is published whole.
 */
final class ExposeWaveformTest extends AbstractDataboxTestCase
{
    use ExposeTestTrait;

    private const string OWNER = KeycloakClientTestMock::USER_UID;
    private const array WAVEFORM = ['duration' => 2.0, 'peaks' => [0.1, 0.5, 0.25]];

    private FakeExposeApi $api;
    private Workspace $workspace;
    private WorkspaceIntegration $integration;
    private string $publicationId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new FakeExposeApi();
        $this->workspace = $this->createWorkspace(['ownerId' => self::OWNER]);
        $this->integration = $this->createExposeIntegration(null, self::OWNER);
        $this->createExposeToken($this->integration, self::OWNER);
        $this->publicationId = $this->api->addPublication('Basket publication');
    }

    public function testTheWaveformsArePublishedWithTheFiles(): void
    {
        $asset = $this->createAudioAsset();
        $this->synchronize($this->createBasketData($asset));

        [$published] = array_values($this->api->getPublicationAssets($this->publicationId));
        $this->assertEquals(self::WAVEFORM, $published['waveform']);
        $subDefinitions = $this->api->getSubDefinitions($published['id']);
        $this->assertEquals(self::WAVEFORM, $subDefinitions['preview']['waveform']);
        $this->assertNull($subDefinitions['thumbnail']['waveform'], 'An image');
    }

    public function testNothingIsSentBeforeTheWaveformIsComputed(): void
    {
        $asset = $this->createAudioAsset(withWaveform: false);
        $this->synchronize($this->createBasketData($asset));

        [$published] = array_values($this->api->getPublicationAssets($this->publicationId));
        $this->assertNull($published['waveform']);
    }

    public function testAClipIsPublishedWithoutTheWaveformOfTheWholeFile(): void
    {
        if (null === new ExecutableFinder()->find('ffmpeg') || null === new ExecutableFinder()->find('ffprobe')) {
            $this->markTestSkipped('ffmpeg is not available');
        }

        $asset = $this->createAudioAsset();
        $this->synchronize($this->createBasketData($asset, ['timeRanges' => [['s' => 0.5, 'e' => 1.5]]]));

        [$published] = array_values($this->api->getPublicationAssets($this->publicationId));
        $this->assertTrue($published['uploaded']);
        $this->assertNull($published['waveform']);
        $this->assertNull($this->api->getSubDefinitions($published['id'])['preview']['waveform']);
    }

    /**
     * Serves a sound for the audio files (when ffmpeg is there to make one), "content of <path>" otherwise.
     */
    private static function createFileFetcher(): FileFetcher
    {
        return new class extends FileFetcher {
            public function __construct()
            {
            }

            public function isFetchable(File $file): bool
            {
                return true;
            }

            public function getFile(File $file, ?string $path = null): string
            {
                $path ??= (string) tempnam(sys_get_temp_dir(), 'fetch-file');
                if (str_starts_with((string) $file->getType(), 'audio/') && null !== new ExecutableFinder()->find('ffmpeg')) {
                    new Process(['ffmpeg', '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-f', 'wav', $path])->mustRun();
                } else {
                    file_put_contents($path, 'content of '.$file->getPath());
                }

                return $path;
            }
        };
    }

    /**
     * An audio asset whose preview is an audio file too.
     */
    private function createAudioAsset(bool $withWaveform = true): Asset
    {
        $em = self::getEntityManager();
        $asset = $this->createPublishableAsset($this->workspace, self::OWNER, 'sound.wav', 'audio/wav', 'wav');
        $files = [$asset->getSource()];
        foreach ($em->getRepository(AssetRendition::class)->findBy(['asset' => $asset->getId()]) as $rendition) {
            if ('expose-preview' === $rendition->getDefinition()->getName()) {
                $rendition->getFile()->setType('audio/wav');
                $files[] = $rendition->getFile();
            }
        }
        if ($withWaveform) {
            foreach ($files as $file) {
                $em->persist(new FileWaveform($file, new Waveform(self::WAVEFORM['duration'], self::WAVEFORM['peaks'])));
            }
        }
        $em->flush();

        return $asset;
    }

    /**
     * @param array<string, mixed>|null $clip
     */
    private function createBasketData(Asset $asset, ?array $clip = null): IntegrationData
    {
        $em = self::getEntityManager();
        $basket = $this->createBasket(['ownerId' => self::OWNER, 'name' => 'Selection']);
        $basketAsset = new BasketAsset();
        $basketAsset->setBasket($em->find(Basket::class, $basket->getId()));
        $basketAsset->setAsset($em->find(Asset::class, $asset->getId()));
        $basketAsset->setOwnerId(self::OWNER);
        $basketAsset->setPosition(0);
        $basketAsset->setClip($clip);
        $em->persist($basketAsset);

        $data = new IntegrationData();
        $data->setIntegration($em->find(WorkspaceIntegration::class, $this->integration->getId()));
        $data->setUserId(self::OWNER);
        $data->setObject($basket);
        $data->setName('publication_id');
        $data->setValue(json_encode(['id' => $this->publicationId, 'ignoreRoi' => false], JSON_THROW_ON_ERROR));
        $em->persist($data);
        $em->flush();

        return $data;
    }

    private function synchronize(IntegrationData $data): void
    {
        $em = self::getEntityManager();
        $em->clear();

        $client = self::createExposeClient($this->api);
        $synchronizer = new ExposeSynchronizer(
            $client,
            self::createPublisher($client),
            self::getService(IntegrationManager::class),
            self::getService(IntegrationTokenRepository::class),
            $em,
            new NullLogger(),
            self::getService(UserContextSwitcher::class),
            self::getService(Security::class),
            self::getRenditionSelector(),
        );
        $synchronizer->setLockFactory(new LockFactory(new InMemoryStore()));
        $synchronizer->setPusherManager(self::getService(PusherManager::class));
        $synchronizer->synchronize($em->find(IntegrationData::class, $data->getId()));
    }
}
