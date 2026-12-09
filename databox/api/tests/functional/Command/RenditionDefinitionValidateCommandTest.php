<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Entity\Core\RenditionDefinition;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class RenditionDefinitionValidateCommandTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string INCOMPATIBLE_CHAIN = <<<'YAML'
image:
    transformations:
        - module: imagine
          options: {format: jpeg}
        - module: ffmpeg
          options: {format: audio-mp3}
YAML;

    public function testListsTheDefinitionsThatAreNowRefused(): void
    {
        [$workspace, $defaults] = $this->createWorkspaceWithDefaults('broken');
        [$healthy] = $this->createWorkspaceWithDefaults('healthy');

        // Stored without validation, as before the validation of the chains
        $invalid = $this->createRenditionDefinition($workspace, $defaults->renditionPolicy, 'Basse def', [
            'buildMode' => RenditionDefinition::BUILD_MODE_CUSTOM,
            'definition' => self::INCOMPATIBLE_CHAIN,
        ]);

        $tester = $this->runValidateCommand();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Workspace broken', $display);
        $this->assertStringContainsString($workspace->getId(), $display);
        $this->assertStringContainsString('Basse def', $display);
        $this->assertStringContainsString($invalid->getId(), $display);
        $this->assertStringContainsString('Module "ffmpeg" (step 2 of "image")', $display);
        $this->assertStringContainsString('1 invalid', $display);
        $this->assertStringNotContainsString($healthy->getId(), $display);

        $tester = $this->runValidateCommand(['--workspace' => $healthy->getId()]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('0 invalid', $tester->getDisplay(true));

        $tester = $this->runValidateCommand(['--workspace' => 'broken']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testUnknownWorkspaceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Workspace "unknown" not found');

        $this->runValidateCommand(['--workspace' => 'unknown']);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runValidateCommand(array $input = []): CommandTester
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('app:rendition-definition:validate'));
        $tester->execute($input);

        return $tester;
    }
}
