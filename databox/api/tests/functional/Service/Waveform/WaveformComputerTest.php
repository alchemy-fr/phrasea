<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service\Waveform;

use App\Service\Waveform\WaveformComputer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Computes the waveform of real media files (generated with ffmpeg).
 */
final class WaveformComputerTest extends KernelTestCase
{
    private string $dir;
    private WaveformComputer $computer;

    protected function setUp(): void
    {
        parent::setUp();
        if (null === new ExecutableFinder()->find('ffmpeg') || null === new ExecutableFinder()->find('ffprobe')) {
            $this->markTestSkipped('ffmpeg is not available');
        }

        self::bootKernel();
        $this->computer = self::getContainer()->get(WaveformComputer::class);
        $this->dir = sys_get_temp_dir().'/'.uniqid('waveform-computer-test');
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map(unlink(...), glob($this->dir.'/*') ?: []);
            @rmdir($this->dir);
        }

        parent::tearDown();
    }

    public function testPeaksFollowTheSound(): void
    {
        // 2 s of silence, then 2 s of a sine at half the full scale
        $path = $this->generate('sound.wav', [
            '-f', 'lavfi', '-i', 'aevalsrc=if(lt(t\,2)\,0\,0.5*sin(2*PI*440*t)):s=44100:d=4',
        ]);

        $waveform = $this->computer->compute($path);

        $this->assertNotNull($waveform);
        $this->assertEqualsWithDelta(4, $waveform->duration, 0.05);
        $peaks = $waveform->peaks;
        $this->assertCount(WaveformComputer::PEAK_COUNT, $peaks);
        $half = intdiv(WaveformComputer::PEAK_COUNT, 2);
        $this->assertSame(0.0, max(array_slice($peaks, 0, $half - 5)), 'Silence first');
        foreach (array_slice($peaks, $half + 5) as $peak) {
            // A slice of 8 samples at 4 kHz may miss the crest of the 440 Hz sine by up to 20 %
            $this->assertGreaterThan(0.4, $peak);
            $this->assertLessThanOrEqual(0.51, $peak);
        }
    }

    public function testACompressedStereoSoundIsDownmixed(): void
    {
        $path = $this->generate('sound.flac', [
            '-f', 'lavfi', '-i', 'sine=frequency=220:duration=3:sample_rate=48000',
            '-ac', '2',
        ]);

        $waveform = $this->computer->compute($path);

        $this->assertNotNull($waveform);
        $this->assertEqualsWithDelta(3, $waveform->duration, 0.05);
        $this->assertCount(WaveformComputer::PEAK_COUNT, $waveform->peaks);
        foreach ($waveform->peaks as $peak) {
            $this->assertGreaterThanOrEqual(0, $peak);
            $this->assertLessThanOrEqual(1, $peak);
        }
        // The default amplitude of the sine source is 0.125, lowered by the downmix of ffmpeg
        $this->assertGreaterThan(0.08, max($waveform->peaks));
        $this->assertLessThanOrEqual(0.13, max($waveform->peaks));
    }

    public function testASoundShorterThanThePeakCountGivesOnePeakPerSample(): void
    {
        $path = $this->generate('short.wav', ['-f', 'lavfi', '-i', 'sine=frequency=440:duration=0.1']);

        $waveform = $this->computer->compute($path);

        $this->assertNotNull($waveform);
        $this->assertEqualsWithDelta(0.1 * WaveformComputer::SAMPLE_RATE, count($waveform->peaks), 5);
    }

    public function testAVideoWithoutSoundHasNoWaveform(): void
    {
        $path = $this->generate('video.mp4', ['-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x120:rate=25', '-pix_fmt', 'yuv420p']);

        $this->assertNull($this->computer->compute($path));
    }

    public function testANonMediaFileHasNoWaveform(): void
    {
        $path = $this->dir.'/text.mp3';
        file_put_contents($path, 'Not a sound');

        $this->assertNull($this->computer->compute($path));
    }

    /**
     * @param list<string> $input
     */
    private function generate(string $name, array $input): string
    {
        $path = $this->dir.'/'.$name;
        new Process(['ffmpeg', '-y', '-loglevel', 'error', ...$input, $path])->mustRun();

        return $path;
    }
}
