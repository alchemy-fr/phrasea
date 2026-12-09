<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mcp\Tool;

use App\Entity\Publication;
use App\Entity\PublicationConfig;
use App\Mcp\Tool\ToolSchemas;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The shared schemas are hand-written constants: make sure they are valid JSON Schemas
 * that accept what the API accepts.
 */
class ToolSchemasTest extends TestCase
{
    #[DataProvider('getConfigs')]
    public function testConfigSchema(mixed $config, bool $valid): void
    {
        $this->assertSame($valid, $this->isValid(ToolSchemas::CONFIG, $config));
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function getConfigs(): array
    {
        return [
            'null' => [null, true],
            'empty' => [new \stdClass(), true],
            'full' => [[
                'enabled' => true,
                'publiclyListed' => false,
                'layout' => 'mapbox',
                'theme' => 'dark',
                'css' => 'body {}',
                'downloadEnabled' => true,
                'downloadViaEmail' => false,
                'includeDownloadTermsInArchive' => true,
                'beginsAt' => '2026-01-01T00:00:00+00:00',
                'expiresAt' => '2027-01-01T00:00:00+00:00',
                'securityMethod' => 'password',
                'securityOptions' => ['password' => 's3cret'],
                'terms' => ['enabled' => true, 'text' => '<p>Terms</p>', 'url' => 'https://example.com'],
                'downloadTerms' => ['enabled' => false],
                'mapOptions' => ['lat' => 48.85, 'lng' => 2.35, 'zoom' => 5, 'mapLayout' => 'streets'],
                'layoutOptions' => ['displayMap' => true, 'displayMapPins' => false, 'logoUrl' => 'https://example.com/logo.png'],
            ], true],
            'public security' => [['securityMethod' => null], true],
            'unknown layout' => [['layout' => 'carousel'], false],
            'unknown security method' => [['securityMethod' => 'ldap'], false],
            'wrong type' => [['enabled' => 'yes'], false],
            'not an object' => ['grid', false],
        ];
    }

    #[DataProvider('getTranslations')]
    public function testTranslationsSchema(mixed $translations, bool $valid): void
    {
        $this->assertSame($valid, $this->isValid(ToolSchemas::TRANSLATIONS, $translations));
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function getTranslations(): array
    {
        return [
            'null' => [null, true],
            'by locale' => [['fr' => ['title' => 'Titre', 'description' => 'Desc'], 'de' => ['title' => 'Titel']], true],
            'locale not an object' => [['fr' => 'Titre'], false],
            'title not a string' => [['fr' => ['title' => 42]], false],
        ];
    }

    public function testConfigSchemaMatchesTheWritablePublicationConfig(): void
    {
        $writable = [];
        foreach ((new \ReflectionClass(PublicationConfig::class))->getProperties() as $property) {
            foreach ($property->getAttributes(Groups::class) as $attribute) {
                if (in_array(Publication::GROUP_WRITE, $attribute->newInstance()->groups, true)) {
                    $writable[] = $property->getName();
                }
            }
        }

        $this->assertNotEmpty($writable);
        $this->assertEqualsCanonicalizing($writable, array_keys(ToolSchemas::CONFIG['properties']));
    }

    #[DataProvider('getWebVTTs')]
    public function testWebVTTSchema(mixed $webVTT, bool $valid): void
    {
        $this->assertSame($valid, $this->isValid(ToolSchemas::WEBVTT, $webVTT));
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function getWebVTTs(): array
    {
        return [
            'null' => [null, true],
            'none' => [[], true],
            'tracks' => [[
                ['label' => 'English', 'locale' => 'en', 'content' => 'WEBVTT'],
                ['id' => 'b6f2b5d0-3b5e-4a0a-9a3e-0d6c1f0f4a11', 'label' => 'Français', 'locale' => 'fr', 'kind' => 'captions', 'content' => 'WEBVTT'],
            ], true],
            'no content' => [[['label' => 'English', 'locale' => 'en']], false],
            'label too short' => [[['label' => 'E', 'locale' => 'en', 'content' => 'WEBVTT']], false],
            'not a list' => [['label' => 'English'], false],
        ];
    }

    public function testLayoutsMatchTheClient(): void
    {
        // Keep in sync with LayoutEnum in expose/client/src/types.ts
        $this->assertEqualsCanonicalizing(
            ['gallery', 'grid', 'download', 'mapbox'],
            ToolSchemas::CONFIG['properties']['layout']['enum'],
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isValid(array $schema, mixed $data): bool
    {
        return (new Validator())
            ->validate(Helper::toJSON($data), Helper::toJSON($schema))
            ->isValid();
    }
}
