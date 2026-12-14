<?php

declare(strict_types=1);

namespace App\Tests\Unit\Rendition;

use Alchemy\RenditionFactory\Config\BuildConfigValidator;
use Alchemy\RenditionFactory\Exception\UnsupportedSourceFileException;
use Alchemy\RenditionFactory\Transformer\Document\DocumentToPdfTransformerModule;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\DocumentFormat;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\DocumentFormatDetector;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\PdfConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * With a stand-in for LibreOffice; the real conversions are in the functional suite
 * (DocumentToPdfConversionTest).
 */
class DocumentToPdfTest extends TestCase
{
    use DocumentToPdfTestTrait;

    /**
     * @return iterable<string, array{string, DocumentFormat}>
     */
    public static function getSupportedDocuments(): iterable
    {
        yield 'docx' => ['docx', DocumentFormat::Docx];
        yield 'odt' => ['odt', DocumentFormat::Odt];
        yield 'rtf' => ['rtf', DocumentFormat::Rtf];
        yield 'txt' => ['txt', DocumentFormat::Text];
        yield 'csv' => ['csv', DocumentFormat::Text];
    }

    #[DataProvider('getSupportedDocuments')]
    public function testFormatIsToldFromTheContent(string $kind, DocumentFormat $expected): void
    {
        $this->assertSame($expected, (new DocumentFormatDetector())->detect($this->createDocument($kind)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getUnsupportedDocuments(): iterable
    {
        yield 'html' => ['html', 'text/html'];
        yield 'flat odt' => ['fodt', 'application/vnd.oasis.opendocument.text'];
        yield 'svg' => ['svg', 'image/svg+xml'];
        yield 'random binary' => ['binary', 'application/msword'];
        yield 'zip archive' => ['zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        yield 'empty file' => ['empty', 'text/plain'];
    }

    #[DataProvider('getUnsupportedDocuments')]
    public function testUnsupportedContentIsRefusedWithoutLaunchingLibreoffice(string $kind, string $declaredType): void
    {
        $this->createCreator(new PdfConverter($this->createFakeLibreoffice()));

        try {
            $this->convert($this->createDocument($kind), $declaredType);
            $this->fail('An unsupported source file must be refused');
        } catch (UnsupportedSourceFileException) {
        }

        $this->assertFileDoesNotExist($this->reportDir.'/args', 'LibreOffice must not be launched');
    }

    public function testPdfIsPassedThroughWhateverItsDeclaredType(): void
    {
        $this->createCreator(new PdfConverter($this->createFakeLibreoffice()));
        $path = $this->workDir.'/inputs/document.bin';
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");

        $output = $this->convert($path, 'application/octet-stream');

        $this->assertSame($path, $output->getPath());
        $this->assertSame('application/pdf', $output->getType());
        $this->assertFileDoesNotExist($this->reportDir.'/args');
    }

    public function testLibreofficeRunsWithADisposableProfileAndNothingFromTheWorker(): void
    {
        $this->createCreator(new PdfConverter($this->createFakeLibreoffice()));
        putenv(self::SECRET_VARIABLE.'=s3cr3t');
        $_ENV[self::SECRET_VARIABLE] = 's3cr3t';
        $_SERVER[self::SECRET_VARIABLE] = 's3cr3t';

        $output = $this->convert($this->createDocument('docx'), 'application/octet-stream');

        $this->assertSame('application/pdf', $output->getType());
        $this->assertStringStartsWith('%PDF-', file_get_contents($output->getPath()));

        $env = $this->readEnv();
        $this->assertArrayNotHasKey(self::SECRET_VARIABLE, $env);
        $expected = ['ALL_PROXY', 'FTP_PROXY', 'HOME', 'HTTPS_PROXY', 'HTTP_PROXY', 'LANG', 'LC_ALL', 'NO_PROXY', 'PATH', 'SAL_USE_VCLPLUGIN', 'TMPDIR', 'all_proxy', 'ftp_proxy', 'http_proxy', 'https_proxy', 'no_proxy'];
        $setByTheShell = ['OLDPWD', 'PWD', 'SHLVL', '_'];
        $this->assertSame([], array_values(array_diff(array_keys($env), $expected, $setByTheShell)), 'Only the variables set for LibreOffice reach it');
        $this->assertSame([], array_values(array_diff($expected, array_keys($env))));
        $this->assertSame('http://127.0.0.1:9', $env['http_proxy']);
        $this->assertSame('', $env['no_proxy']);

        $conversionDir = trim(file_get_contents($this->reportDir.'/cwd'));
        $this->assertSame($conversionDir.'/profile', $env['HOME']);
        $this->assertSame($conversionDir.'/tmp', $env['TMPDIR']);
        $this->assertStringStartsWith(dirname($output->getPath()).'/', $conversionDir, 'The conversion runs in the working directory of the transformation');
        $this->assertDirectoryDoesNotExist($conversionDir, 'The conversion directory is removed');

        $this->assertSame("yes\n", file_get_contents($this->reportDir.'/profile'), 'The hardened profile is in place');

        $args = file($this->reportDir.'/args', FILE_IGNORE_NEW_LINES);
        $this->assertContains('-env:UserInstallation=file://'.$conversionDir.'/profile', $args);
        $this->assertContains('--infilter=MS Word 2007 XML', $args);
        foreach (['--headless', '--norestore', '--nolockcheck', '--nologo', '--nodefault'] as $flag) {
            $this->assertContains($flag, $args);
        }
        $this->assertSame($conversionDir.'/document.docx', end($args), 'The input is renamed after its detected format');
    }

    public function testEachConversionHasItsOwnProfile(): void
    {
        $this->createCreator(new PdfConverter($this->createFakeLibreoffice()));

        $this->convert($this->createDocument('rtf'), 'text/rtf');
        $firstHome = $this->readEnv()['HOME'];
        $this->convert($this->createDocument('rtf'), 'text/rtf');
        $secondHome = $this->readEnv()['HOME'];

        $this->assertNotSame($firstHome, $secondHome);
        $this->assertDirectoryDoesNotExist($firstHome);
        $this->assertDirectoryDoesNotExist($secondHome);
        $this->assertContains('--infilter=Rich Text Format', file($this->reportDir.'/args', FILE_IGNORE_NEW_LINES));
    }

    public function testTimeoutOptionIsValidated(): void
    {
        $validator = new BuildConfigValidator(
            new ServiceLocator([DocumentToPdfTransformerModule::NAME => fn () => $this->createModule(new PdfConverter())]),
            new ServiceLocator([]),
        );

        $validator->validate($this->parse(['timeout' => 3600]));

        $this->expectException(InvalidConfigurationException::class);
        $validator->validate($this->parse(['timeout' => 3601]));
    }

    public function testTimeoutMaximumIsConfigurable(): void
    {
        $validator = new BuildConfigValidator(
            new ServiceLocator([DocumentToPdfTransformerModule::NAME => fn () => $this->createModule(new PdfConverter(), 14400)]),
            new ServiceLocator([]),
        );

        $validator->validate($this->parse(['timeout' => 7200]));

        $this->expectException(InvalidConfigurationException::class);
        $validator->validate($this->parse(['timeout' => 14401]));
    }

    public function testTimeoutAboveTheMaximumIsRefusedAtBuildTime(): void
    {
        $this->createCreator(new PdfConverter($this->createFakeLibreoffice()), 600);

        try {
            $this->convert($this->createDocument('txt'), 'text/plain', ['timeout' => 7200]);
            $this->fail('A timeout above the maximum must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Invalid timeout: an integer between 1 and 600 is expected, got 7200', $e->getMessage());
        }

        $this->assertFileDoesNotExist($this->reportDir.'/args', 'LibreOffice must not be launched');
    }

    public function testTimeoutKeepsItsDefault(): void
    {
        $tree = $this->createModule(new PdfConverter(), 14400)->getDocumentation()->getTreeBuilder()->buildTree();
        $config = new Processor()->process($tree, [['module' => DocumentToPdfTransformerModule::NAME, 'options' => []]]);
        $this->assertSame(PdfConverter::DEFAULT_TIMEOUT, $config['options']['timeout']);

        $tree = $this->createModule(new PdfConverter(), 60)->getDocumentation()->getTreeBuilder()->buildTree();
        $config = new Processor()->process($tree, [['module' => DocumentToPdfTransformerModule::NAME, 'options' => []]]);
        $this->assertSame(60, $config['options']['timeout'], 'The default never exceeds the maximum');
    }

    /**
     * @return array<string, string>
     */
    private function readEnv(): array
    {
        $env = [];
        foreach (file($this->reportDir.'/env', FILE_IGNORE_NEW_LINES) as $line) {
            [$name, $value] = explode('=', $line, 2);
            $env[$name] = $value;
        }
        ksort($env, SORT_STRING);

        return $env;
    }
}
