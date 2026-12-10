<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\File;

use App\Entity\Core\File;
use App\Entity\Core\FileWaveform;
use App\Service\Waveform\Waveform;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Asset\AssetApiTestTrait;

/**
 * GET /files/{id}/waveform: the waveform computed by the rendition jobs, read as the file is (see FileVoter).
 */
final class FileWaveformApiTest extends AbstractDataboxTestCase
{
    use AssetApiTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    public function testTheWaveformIsReadWithTheFile(): void
    {
        $file = $this->createAudioSource();
        $this->addWaveform($file, new Waveform(12.5, [0.0, 0.25, 1.0]));

        $response = $this->request('GET', '/files/'.$file->getId().'/waveform', self::OWNER);
        $this->assertResponseIsSuccessful();
        $this->assertEquals(['duration' => 12.5, 'peaks' => [0, 0.25, 1]], $response->toArray());

        $this->request('GET', '/files/'.$file->getId().'/waveform', self::OTHER);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testNotFoundUntilComputed(): void
    {
        $file = $this->createAudioSource();

        $this->request('GET', '/files/'.$file->getId().'/waveform', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testNotServedForARefusedContent(): void
    {
        $file = $this->createAudioSource();
        $this->addWaveform($file, new Waveform(1.0, [0.5]));
        $file->rejectContent('Refused');
        self::getEntityManager()->flush();

        $this->request('GET', '/files/'.$file->getId().'/waveform', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testNotServedForAFailedAnalysis(): void
    {
        $file = $this->createAudioSource();
        $this->addWaveform($file, new Waveform(1.0, [0.5]));
        $file->setAnalysisResult(File::ANALYSIS_FAILED);
        self::getEntityManager()->flush();

        $this->request('GET', '/files/'.$file->getId().'/waveform', self::OWNER);
        $this->assertResponseStatusCodeSame(404);
    }

    private function createAudioSource(): File
    {
        $workspace = $this->createOwnedWorkspace();
        $file = $this->createFile($workspace, ['type' => 'audio/mpeg', 'path' => 'https://example.com/'.uniqid().'.mp3']);
        $asset = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
        $asset->setSource($file);
        self::getEntityManager()->flush();

        return $file;
    }

    private function addWaveform(File $file, Waveform $waveform): void
    {
        $em = self::getEntityManager();
        $em->persist(new FileWaveform($file, $waveform));
        $em->flush();
    }
}
