<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Loader;

use Alchemy\Workflow\Loader\YamlLoader;
use PHPUnit\Framework\TestCase;

class YamlLoaderTest extends TestCase
{
    public function testLoadYamlOK(): void
    {
        $loader = new YamlLoader();
        $workflow = $loader->load(__DIR__.'/../fixtures/file-manipulator.yaml');

        $this->assertEquals('Manipulate file', $workflow->getName());
        $this->assertCount(2, $workflow->getJobs());
        $this->assertEquals(['FOO' => 'bar'], $workflow->getEnv()->getArrayCopy());
        $this->assertArrayHasKey('copy-files', $workflow->getJobs());
        $copyFilesJob = $workflow->getJobs()['copy-files'];
        $this->assertCount(3, $copyFilesJob->getSteps());
        $this->assertCount(0, $copyFilesJob->getEnv());
        $this->assertEquals('env.foo == "bar"', $copyFilesJob->getIf());
    }

    public function testLoadJobQueue(): void
    {
        $loader = new YamlLoader();
        $workflow = $loader->load(__DIR__.'/../fixtures/queues.yaml');

        $this->assertSame('heavy', $workflow->getJobs()['download']->getQueue());
        $this->assertNull($workflow->getJobs()['notify']->getQueue());
    }

    public function testLoadRetryOnInterruption(): void
    {
        $loader = new YamlLoader();

        $this->assertTrue($loader->load(__DIR__.'/../fixtures/retry.yaml')->getJobs()['flaky']->isRetryOnInterruption());
        $this->assertFalse($loader->load(__DIR__.'/../fixtures/retry-no-interruption.yaml')->getJobs()['flaky']->isRetryOnInterruption());
    }
}
