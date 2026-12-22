<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Action;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Action\ShareExportAction;
use App\Automation\Export\RemoteFilesystemFactory;
use App\Repository\Automation\AutomationShareRepository;
use App\Security\ClientUrlHelper;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Asset\Attribute\AttributesResolver;
use App\Service\Share\ShareRenditionUrlGenerator;
use App\Service\Storage\TemporaryFiles;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validation of the configuration; the exports and the checks against the workspace of the
 * automation are tested in the functional suite.
 */
final class ShareExportActionTest extends TestCase
{
    private const string UNKNOWN_ID = '00000000-0000-4000-8000-000000000000';

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function validate(array $config): array
    {
        $action = new ShareExportAction(
            $this->createStub(EntityManagerInterface::class),
            new RemoteFilesystemFactory(),
            $this->createStub(AutomationShareRepository::class),
            new \ReflectionClass(ShareRenditionUrlGenerator::class)->newInstanceWithoutConstructor(),
            $this->createStub(AttributesResolver::class),
            AttributeTypeRegistryTestFactory::create(),
            new \ReflectionClass(AssetNameResolver::class)->newInstanceWithoutConstructor(),
            new ClientUrlHelper('https://databox.test'),
            new TemporaryFiles(sys_get_temp_dir()),
        );

        return $action->validateConfig($config);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function config(array $overrides = []): array
    {
        return array_merge([
            'protocol' => 's3',
            's3' => [
                'bucket' => 'exports',
                'accessKeyId' => 'AKIA',
                'secretAccessKey' => 's3cr3t',
            ],
            'renditionIds' => [self::UNKNOWN_ID],
        ], $overrides);
    }

    public function testConfigIsNormalized(): void
    {
        $preview = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $title = '11111111-1111-4111-8111-111111111111';
        $keywords = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

        $this->assertSame([
            'protocol' => 'ftp',
            'pathTemplate' => '{savedSearch}/{automation}-{datetime}.xlsx',
            'renditionIds' => [$preview],
            'attributeIds' => [$title, $keywords],
            'locale' => 'fr',
            'uploadWhenEmpty' => false,
            'ftp' => [
                'host' => 'ftp.example.com',
                'port' => 21,
                'username' => 'bob',
                'password' => null,
                'ssl' => false,
                'passive' => true,
                'root' => '',
            ],
        ], $this->validate([
            'protocol' => 'ftp',
            'pathTemplate' => '',
            'renditionIds' => [' '.$preview, '/rendition-definitions/'.$preview],
            'attributeIds' => [$title, ' '.strtoupper($keywords).' ', $title],
            'locale' => 'fr',
            'ftp' => ['host' => 'ftp.example.com', 'username' => 'bob'],
            's3' => ['bucket' => 'b'],
        ]));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigs(): array
    {
        return [
            'unknown protocol' => [self::config(['protocol' => 'webdav']), 'protocol'],
            'missing bucket' => [self::config(['s3' => ['accessKeyId' => 'a']]), 's3.bucket'],
            'no rendition' => [self::config(['renditionIds' => []]), 'renditionIds'],
            'blank rendition' => [self::config(['renditionIds' => ['']]), 'renditionIds'],
            'rendition name' => [self::config(['renditionIds' => ['preview']]), 'renditionIds'],
            'parent directory' => [self::config(['pathTemplate' => '../{automation}.xlsx']), 'pathTemplate'],
            'asset variable' => [self::config(['pathTemplate' => '{assetId}.xlsx']), 'pathTemplate'],
            'too many attributes' => [self::config(['attributeIds' => array_map(fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, ShareExportAction::MAX_ATTRIBUTES + 1))]), 'attributeIds'],
            'invalid attribute' => [self::config(['attributeIds' => [42]]), 'attributeIds'],
            'attribute slug' => [self::config(['attributeIds' => ['title']]), 'attributeIds'],
            'invalid locale' => [self::config(['locale' => 'fr fr']), 'locale'],
            'invalid uploadWhenEmpty' => [self::config(['uploadWhenEmpty' => 'yes']), 'uploadWhenEmpty'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigs(array $config, string $path): void
    {
        try {
            $this->validate($config);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            $this->assertSame($path, $e->getConstraintViolationList()->get(0)->getPropertyPath());
        }
    }
}
