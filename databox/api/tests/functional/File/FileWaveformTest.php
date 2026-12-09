<?php

declare(strict_types=1);

namespace App\Tests\Functional\File;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use App\Consumer\Handler\File\ComputeFileWaveform;
use App\Consumer\Handler\File\ComputeFileWaveformHandler;
use App\Entity\Core\File;
use App\Entity\Core\FileWaveform;
use App\Entity\Core\Workspace;
use App\Integration\Core\Rendition\RenditionBuildAction;
use App\Repository\Core\FileWaveformRepository;
use App\Service\Waveform\FileWaveformManager;
use App\Service\Waveform\Waveform;
use App\Service\Workspace\WorkspaceDefaults;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The waveform of an audio file is computed by the rendition job building (or picking) it;
 * app:file:compute-waveforms has it computed for the files stored before.
 */
final class FileWaveformTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string OWNER = KeycloakClientTestMock::USER_UID;

    private Workspace $workspace;
    private WorkspaceDefaults $defaults;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        [$this->workspace, $this->defaults] = $this->createWorkspaceWithDefaults('ws-waveform', self::OWNER);
    }

    public function testTheRenditionJobComputesTheWaveformOfItsFile(): void
    {
        $this->skipWithoutFfmpeg();

        // The source picked as is: the rendition file is the source
        $source = $this->createSoundFile();
        $asset = $this->createAsset(['workspace' => $this->workspace, 'no_flush' => true]);
        $asset->setSource($source);
        self::getEntityManager()->flush();

        try {
            self::getService(RenditionBuildAction::class)->handle($this->createRunContext([
                'assetId' => $asset->getId(),
                'definition' => $this->defaults->renditionDefinitions['source']->getId(),
            ]));
        } finally {
            @unlink((string) $source->localTmpPath);
        }

        $waveform = $this->getWaveform($source);
        $this->assertNotNull($waveform);
        $this->assertCount(2000, $waveform->getPeaks());
    }

    public function testOnlyTheReadableAudioFilesAreComputable(): void
    {
        $manager = self::getService(FileWaveformManager::class);

        $this->assertTrue($manager->isComputable($this->createFile('audio/mpeg')));
        $this->assertFalse($manager->isComputable($this->createFile('image/jpeg')));
        $this->assertFalse($manager->isComputable($this->createFile('audio/mpeg', importPending: true)));

        $private = $this->createFile('audio/mpeg');
        $private->setPathPublic(false);
        $this->assertFalse($manager->isComputable($private));

        $rejected = $this->createFile('audio/mpeg');
        $rejected->rejectContent('Refused');
        $this->assertFalse($manager->isComputable($rejected));

        $failed = $this->createFile('audio/mpeg');
        $failed->setAnalysisResult(File::ANALYSIS_FAILED);
        $this->assertFalse($manager->isComputable($failed));

        $bypassed = $this->createFile('audio/mpeg');
        $bypassed->setAnalysisResult(File::ANALYSIS_FAILED);
        $bypassed->bypassAnalysis();
        $this->assertTrue($manager->isComputable($bypassed));
    }

    public function testTheWaveformIsComputedOnceThenReplacedInPlace(): void
    {
        $this->skipWithoutFfmpeg();

        $file = $this->createSoundFile();
        $manager = self::getService(FileWaveformManager::class);
        try {
            $manager->compute($file);
            $waveform = $this->getWaveform($file);
            $this->assertNotNull($waveform);
            $this->assertEqualsWithDelta(2, $waveform->getDuration(), 0.05);
            $this->assertCount(2000, $waveform->getPeaks());
            $this->assertSame(FileWaveform::VERSION, $waveform->getVersion());

            $waveform->setWaveform(new Waveform(1.0, [0.5]));
            self::getEntityManager()->flush();

            $manager->compute($file);
            $this->assertSame([0.5], $this->getWaveform($file)->getPeaks(), 'Kept when it exists');

            $manager->compute($file, force: true);
            $recomputed = $this->getWaveform($file);
            $this->assertSame($waveform->getId(), $recomputed->getId());
            $this->assertCount(2000, $recomputed->getPeaks());
        } finally {
            @unlink((string) $file->localTmpPath);
        }

        $this->assertCount(1, self::getService(FileWaveformRepository::class)->findAll());
    }

    public function testTheCommandHandlerComputesAgainWhenForced(): void
    {
        $this->skipWithoutFfmpeg();

        $file = $this->createSoundFile();
        $em = self::getEntityManager();
        $em->persist(new FileWaveform($file, new Waveform(1.0, [0.5])));
        $em->flush();

        $handler = self::getService(ComputeFileWaveformHandler::class);
        try {
            $handler(new ComputeFileWaveform($file->getId()));
            $this->assertSame([0.5], $this->getWaveform($file)->getPeaks());

            $handler(new ComputeFileWaveform($file->getId(), force: true));
            $this->assertCount(2000, $this->getWaveform($file)->getPeaks());
        } finally {
            @unlink((string) $file->localTmpPath);
        }
    }

    public function testTheFilesItCannotReadAreLeftWithout(): void
    {
        $manager = self::getService(FileWaveformManager::class);
        $manager->compute($this->createFile('image/jpeg'));

        $private = $this->createFile('audio/mpeg');
        $private->setPathPublic(false);
        self::getEntityManager()->flush();
        $manager->compute($private);

        $this->assertSame([], self::getService(FileWaveformRepository::class)->findAll());
    }

    public function testTheWaveformIsDeletedWithItsFile(): void
    {
        $file = $this->createFile('audio/mpeg');
        $em = self::getEntityManager();
        $em->persist(new FileWaveform($file, new Waveform(1.0, [0.5])));
        $em->flush();
        $em->clear();

        $em->remove($em->find(File::class, $file->getId()));
        $em->flush();

        $this->assertSame([], self::getService(FileWaveformRepository::class)->findAll());
    }

    private function getWaveform(File $file): ?FileWaveform
    {
        $waveform = self::getService(FileWaveformRepository::class)->findOneByFileId($file->getId());
        if (null !== $waveform) {
            // The file stays managed: its sound is served from localTmpPath
            self::getEntityManager()->refresh($waveform);
        }

        return $waveform;
    }

    /**
     * An audio file served from a generated sound, without downloading its URL.
     */
    private function createSoundFile(): File
    {
        $file = $this->createFile('audio/wav');
        $path = sys_get_temp_dir().'/'.uniqid('waveform-test').'.wav';
        new Process(['ffmpeg', '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', $path])->mustRun();
        $file->localTmpPath = $path;

        return $file;
    }

    private function createFile(string $type, bool $importPending = false): File
    {
        $em = self::getEntityManager();
        $file = new File();
        $file->setWorkspace($em->find(Workspace::class, $this->workspace->getId()));
        $file->setStorage(File::STORAGE_URL);
        $file->setPath('https://example.com/'.uniqid());
        $file->setPathPublic(true);
        $file->setType($type);
        $file->setImportPending($importPending);
        $em->persist($file);
        $em->flush();

        return $file;
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private function createRunContext(array $inputs): RunContext
    {
        return new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            new Inputs($inputs),
            new EnvContainer(),
            new Outputs(),
        );
    }

    private function skipWithoutFfmpeg(): void
    {
        if (null === new ExecutableFinder()->find('ffmpeg') || null === new ExecutableFinder()->find('ffprobe')) {
            $this->markTestSkipped('ffmpeg is not available');
        }
    }
}
