<?php

declare(strict_types=1);

namespace App\Tests\Unit\Rendition;

use Alchemy\RenditionFactory\Config\YamlLoader;
use Alchemy\RenditionFactory\Context\TransformationContextFactory;
use Alchemy\RenditionFactory\DTO\BuildConfig\BuildConfig;
use Alchemy\RenditionFactory\DTO\OutputFileInterface;
use Alchemy\RenditionFactory\FileFamilyGuesser;
use Alchemy\RenditionFactory\MimeType\MimeTypeGuesser;
use Alchemy\RenditionFactory\RenditionCreator;
use Alchemy\RenditionFactory\Transformer\Document\DocumentToPdfTransformerModule;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\DocumentFormatDetector;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\PdfConverter;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Documents to convert and the rendition creator converting them with the document_to_pdf
 * module, with a fake or the real LibreOffice.
 */
trait DocumentToPdfTestTrait
{
    private const string SECRET_VARIABLE = 'RENDITION_TEST_SECRET';

    private string $workDir;
    private string $reportDir;
    private RenditionCreator $creator;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir().'/'.uniqid('document-to-pdf-test-');
        $this->reportDir = $this->workDir.'/report';
        mkdir($this->workDir.'/inputs', recursive: true);
        mkdir($this->reportDir);
    }

    protected function tearDown(): void
    {
        if (isset($this->creator)) {
            $this->creator->cleanUp();
        }
        exec('rm -rf '.escapeshellarg($this->workDir));
        putenv(self::SECRET_VARIABLE);
        unset($_ENV[self::SECRET_VARIABLE], $_SERVER[self::SECRET_VARIABLE]);
    }

    public static function writeDocx(string $path, string $text, ?string $linkedImageUrl = null): void
    {
        $relationships = '';
        $drawing = '';
        if (null !== $linkedImageUrl) {
            $relationships = sprintf(
                '<Relationship Id="rIdImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="%s" TargetMode="External"/>',
                htmlspecialchars($linkedImageUrl, ENT_XML1),
            );
            $drawing = <<<'XML'
<w:p><w:r><w:drawing><wp:inline><wp:extent cx="952500" cy="952500"/><wp:docPr id="1" name="Picture 1"/>
<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>
<pic:nvPicPr><pic:cNvPr id="1" name="image.png"/><pic:cNvPicPr/></pic:nvPicPr>
<pic:blipFill><a:blip r:link="rIdImage"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>
<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="952500" cy="952500"/></a:xfrm><a:prstGeom prst="rect"/></pic:spPr>
</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>
XML;
        }

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);
        $zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);
        $zip->addFromString('word/_rels/document.xml.rels', <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">$relationships</Relationships>
XML);
        $text = htmlspecialchars($text, ENT_XML1);
        $zip->addFromString('word/document.xml', <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
    xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
    xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
    xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
    xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">
<w:body><w:p><w:r><w:t>$text</w:t></w:r></w:p>$drawing</w:body>
</w:document>
XML);
        $zip->close();
    }

    public static function writeOdt(string $path, string $text, ?string $linkedImageUrl = null): void
    {
        $text = htmlspecialchars($text, ENT_XML1);
        $image = null === $linkedImageUrl ? '' : sprintf(
            '<draw:frame draw:name="image" text:anchor-type="as-char" svg:width="2cm" svg:height="2cm"><draw:image xlink:href="%s" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame>',
            htmlspecialchars($linkedImageUrl, ENT_XML1),
        );

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/manifest.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">
<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.text"/>
<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>
</manifest:manifest>
XML);
        $zip->addFromString('content.xml', <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"
    xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"
    xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0"
    xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0"
    xmlns:xlink="http://www.w3.org/1999/xlink" office:version="1.3">
<office:body><office:text><text:p>$text$image</text:p></office:text></office:body>
</office:document-content>
XML);
        $zip->close();
    }

    private function createDocument(string $kind): string
    {
        $path = $this->workDir.'/inputs/'.uniqid('document-').'.'.$kind;

        match ($kind) {
            'docx' => self::writeDocx($path, 'Hello from Word'),
            'odt' => self::writeOdt($path, 'Hello from Writer'),
            'rtf' => file_put_contents($path, '{\rtf1\ansi Hello from RTF\par}'),
            'txt' => file_put_contents($path, "Hello from a plain text file\nSecond line\n"),
            'csv' => file_put_contents($path, "name,city,year\nAlice,Paris,2024\nBob,Lyon,2025\nCarol,Nice,2026\n"),
            'html' => file_put_contents($path, '<!DOCTYPE html><html><body><p>Hello</p><img src="http://127.0.0.1:9/image.png"></body></html>'),
            'fodt' => file_put_contents($path, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<office:document xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"
    xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"
    office:version="1.3" office:mimetype="application/vnd.oasis.opendocument.text">
<office:body><office:text><text:p>Hello</text:p></office:text></office:body>
</office:document>
XML),
            'svg' => file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>'),
            'binary' => file_put_contents($path, "\x00\x01\x02\x03".random_bytes(4096)),
            'zip' => $this->writeZip($path),
            'empty' => touch($path),
            default => throw new \LogicException(sprintf('Unknown document kind "%s"', $kind)),
        };

        return $path;
    }

    private function writeZip(string $path): void
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'Not an office document');
        $zip->close();
    }

    /**
     * A stand-in for LibreOffice reporting what it was given: arguments, environment,
     * working directory and profile; it writes a fake PDF where LibreOffice would.
     */
    private function createFakeLibreoffice(bool $hang = false): string
    {
        $report = escapeshellarg($this->reportDir);
        $body = $hang
            ? <<<SH
sleep 60 &
echo \$\$ > $report/pids
echo \$! >> $report/pids
sleep 60
SH
            : <<<SH
out=""
prev=""
for arg in "\$@"; do
    if [ "\$prev" = "--outdir" ]; then out="\$arg"; fi
    prev="\$arg"
done
printf '%s\\n' "\$@" > $report/args
env > $report/env
pwd > $report/cwd
if [ -f "\$HOME/user/registrymodifications.xcu" ]; then echo yes > $report/profile; else echo no > $report/profile; fi
printf '%%PDF-1.4 fake\\n' > "\$out/document.pdf"
SH;

        $path = $this->workDir.'/fake-libreoffice';
        file_put_contents($path, "#!/bin/sh\n".$body."\n");
        chmod($path, 0755);

        return $path;
    }

    private function createModule(PdfConverter $converter, ?int $maxTimeout = null): DocumentToPdfTransformerModule
    {
        return null === $maxTimeout
            ? new DocumentToPdfTransformerModule($converter, new DocumentFormatDetector())
            : new DocumentToPdfTransformerModule($converter, new DocumentFormatDetector(), $maxTimeout);
    }

    private function createCreator(PdfConverter $converter, ?int $maxTimeout = null): void
    {
        $this->creator = new RenditionCreator(
            new TransformationContextFactory(new MimeTypeGuesser(), $this->workDir.'/rendition'),
            new FileFamilyGuesser(),
            new ServiceLocator([DocumentToPdfTransformerModule::NAME => fn () => $this->createModule($converter, $maxTimeout)]),
            new ServiceLocator([]),
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function convert(string $path, string $declaredType, array $options = []): OutputFileInterface
    {
        return $this->creator->createRendition($path, $declaredType, $this->parse($options));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function parse(array $options): BuildConfig
    {
        $options = json_encode((object) $options, JSON_THROW_ON_ERROR);

        return (new YamlLoader())->parse(<<<YAML
document: &transformations
    transformations:
        - module: document_to_pdf
          options: $options
image: *transformations
unknown: *transformations

YAML);
    }
}
