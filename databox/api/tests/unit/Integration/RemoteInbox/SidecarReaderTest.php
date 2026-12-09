<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\RemoteInbox;

use App\Integration\Core\RemoteInbox\SidecarReader;
use PHPUnit\Framework\TestCase;

final class SidecarReaderTest extends TestCase
{
    private const string SHA256 = '2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824';

    public function testChecksum(): void
    {
        $this->assertSame(['checksum' => 'sha256:'.self::SHA256], SidecarReader::read('sha256', self::SHA256."  a.jpg\n"));
        $this->assertSame(['checksum' => 'sha256:'.self::SHA256], SidecarReader::read('sha256', strtoupper(self::SHA256)));
        $this->assertSame(['checksum' => 'md5:5d41402abc4b2a76b9719d911017c592'], SidecarReader::read('md5', '5d41402abc4b2a76b9719d911017c592 *a.jpg'));
    }

    public function testInvalidChecksum(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid .md5 sidecar');

        SidecarReader::read('md5', self::SHA256);
    }

    public function testJson(): void
    {
        $this->assertSame(['title' => 'Sunset', 'meta' => ['credit' => 'Jane']], SidecarReader::read('json', '{"title":"Sunset","meta":{"credit":"Jane"}}'));
    }

    public function testInvalidJson(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid JSON sidecar: a JSON object is expected');

        SidecarReader::read('json', '["a"]');
    }

    public function testXml(): void
    {
        $xml = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <asset>
                <title> Sunset </title>
                <keyword>sea</keyword>
                <keyword>sky</keyword>
                <credit><name>Jane</name></credit>
            </asset>
            XML;

        $this->assertSame([
            'title' => 'Sunset',
            'keyword' => ['sea', 'sky'],
            'credit' => ['name' => 'Jane'],
        ], SidecarReader::read('xml', $xml));
    }

    public function testXmlEntitiesAreNotLoaded(): void
    {
        $xml = <<<XML
            <?xml version="1.0"?>
            <!DOCTYPE asset [<!ENTITY secret SYSTEM "file:///etc/hostname">]>
            <asset><title>&secret;</title></asset>
            XML;

        $this->assertSame(['title' => ''], SidecarReader::read('xml', $xml));
    }

    public function testInvalidXml(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid XML sidecar');

        SidecarReader::read('xml', '<asset>');
    }

    public function testExtensionsByIncreasingPriority(): void
    {
        $this->assertSame(['sha256', 'md5', 'json', 'xml'], SidecarReader::getExtensions());
    }
}
