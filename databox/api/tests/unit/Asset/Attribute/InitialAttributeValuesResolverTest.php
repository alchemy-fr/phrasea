<?php

declare(strict_types=1);

namespace App\Tests\Unit\Asset\Attribute;

use Alchemy\NotifierBundle\Manager\NotifierManager;
use Alchemy\NotifierBundle\NotifierState;
use Alchemy\NotifierBundle\Subscriber\UserDirectoryRegistry;
use Alchemy\NotifierBundle\Topic\TopicRegistry;
use App\Attribute\AttributeAssigner;
use App\Attribute\AttributeTypeRegistry;
use App\Attribute\Type\TextAttributeType;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Integration\IntegrationRegistry;
use App\Notification\ExceptionNotifier;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Repository\Core\AttributeRepository;
use App\Service\Asset\Attribute\AttributeValueResolver;
use App\Service\Asset\Attribute\InitialAttributeValuesResolver;
use App\Service\Asset\Attribute\TemplateResolver;
use App\Service\ErrorDisableHandler;
use App\Tests\Unit\Attribute\Type\AttributeTypeRegistryTestFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Nonstandard\Uuid;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Yaml\Yaml;

class InitialAttributeValuesResolverTest extends TestCase
{
    private AttributeAssigner $attributeAssigner;

    public function setUp(): void
    {
        $this->attributeAssigner = new AttributeAssigner(
            AttributeTypeRegistryTestFactory::create(),
            $this->createStub(AttributeRepository::class),
            $this->createStub(EntityManagerInterface::class),
        );
    }

    public static function dataProvider(): array
    {
        return array_map(
            fn ($test) => [
                $test['definitions'],
                $test['metadata'],
                $test['expected'],
            ],
            array_filter(
                // the data file is used for documentation generation AND as a data provider for tests
                Yaml::parseFile(__DIR__.'/../../../../src/Documentation/InitialAttributeValuesResolverData.yaml'),
                fn ($test) => $test['test'] ?? true
            )
        );
    }

    /**
     * @param array<string, string|string[]> $metadata
     */
    #[DataProvider('dataProvider')]
    public function testResolveInitialAttributes(array $definitions, ?array $metadata, array $expected): void
    {
        $attributeDefinitions = [];

        $workspace = $this->createMock(Workspace::class);
        $workspace->method('getId')
            ->willReturn(Uuid::uuid4()->toString());

        foreach ($definitions as $name => $definition) {
            if (null !== ($initialValues = $definition['initialValues'] ?? null)) {
                $initialValues = is_array($initialValues) ? $initialValues : ['_' => $initialValues];
            }
            $ad = $this->createMock(AttributeDefinition::class);
            $ad->method('getName')
                ->willReturn($name);
            $ad->method('isEnabled')
                ->willReturn(true);
            $ad->method('getWorkspace')
                ->willReturn($workspace);
            $ad->method('isMultiple')
                ->willReturn($definition['isMultiple'] ?? false);
            $ad->method('isTranslatable')
                ->willReturn($definition['isTranslatable'] ?? false);
            $ad->method('getInitialValues')
                ->willReturn($initialValues);
            $ad->method('getReadFromMetadata')
                ->willReturn($definition['readFromMetadata'] ?? null);
            $ad->method('getType')
                ->willReturn($definition['type'] ?? TextAttributeType::NAME);
            $attributeDefinitions[] = $ad;
        }

        /** @var AttributeDefinitionRepository $adr */
        $adr = $this->createMock(AttributeDefinitionRepository::class);
        $adr
            ->method('getWorkspaceInitializeDefinitions')
            ->willReturn($attributeDefinitions);

        $fileMock = $this->createMock(File::class);
        $fileMock
            ->method('getMetadata')
            ->willReturnCallback(function (?string $name) use ($metadata) {
                if (null === $name) {
                    return $metadata;
                }

                return $metadata[$name] ?? null;
            });
        $fileMock
            ->method('getMetadataNameValues')
            ->willReturnCallback(function (string $name) use ($metadata) {
                return $metadata[$name] ?? null;
            });

        $assetMock = $this->createMock(Asset::class);
        $assetMock
            ->method('getSource')
            ->willReturn($fileMock);
        $assetMock
            ->method('getId')
            ->willReturn(Uuid::uuid4()->toString());

        $templateResolver = new TemplateResolver();

        $attributeTypeRegistry = $this->createMock(AttributeTypeRegistry::class);
        $textAttributeType = new TextAttributeType();

        $attributeTypeRegistry
            ->method('getType')
            ->willReturn($textAttributeType);

        $attributeValueResolver = new AttributeValueResolver(
            $templateResolver,
            $attributeTypeRegistry,
            $adr,
        );

        $iavr = new InitialAttributeValuesResolver(
            $attributeValueResolver,
            $adr,
            $this->attributeAssigner,
            $this->createExceptionNotifier(),
        );

        $result = [];
        /** @var Attribute $attribute */
        foreach ($iavr->resolveInitialAttributes($assetMock) as $attribute) {
            $n = $attribute->getDefinition()->getName();
            $result[$n] ??= [];
            $l = $attribute->getLocale();
            $result[$n][$l] ??= [];
            $result[$n][$l][] = $attribute->getValue();
        }

        $this->assertEquals($this->normalizeExpected($expected), $result);
    }

    private function createExceptionNotifier(): ExceptionNotifier
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(fn (object $message): Envelope => new Envelope($message));

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);

        return new ExceptionNotifier(
            new NotifierManager(
                $bus,
                new TopicRegistry(['user:exception' => ['channels' => ['email', 'in_app'], 'importance' => 'normal', 'user_configurable' => true]]),
                new NotifierState(true),
                $em,
                new UserDirectoryRegistry([]),
                $this->createStub(Security::class),
            ),
            new ErrorDisableHandler($em, $this->createStub(ManagerRegistry::class)),
            new IntegrationRegistry([]),
        );
    }

    private function normalizeExpected(array $expected): array
    {
        $normalized = [];
        foreach ($expected as $attributeName => $value) {
            if (is_array($value)) {
                if ($this->isNumericArray($value)) {
                    // a simple list of values
                    $normalized[$attributeName] = ['_' => $value];
                } else {
                    // an array with key=locale
                    $normalized[$attributeName] = array_map(
                        fn ($v) => is_array($v) ? $v : [$v],
                        $value
                    );
                }
            } else {
                // a single value
                $normalized[$attributeName] = ['_' => [trim($value)]];
            }
        }

        return $normalized;
    }

    private function isNumericArray($a): bool
    {
        if (!is_array($a)) {
            return false;
        }

        return array_all($a, fn ($v, $k) => is_numeric($k));
    }

    private function normalizeMetadata($data): array
    {
        if (null === $data) {
            return [];
        }
        $normalized = [];
        $data = is_array($data) ? $data : [$data];
        foreach ($data as $key => $value) {
            $values = is_array($value) ? array_values($value) : [$value];
            [$group, $tag] = explode(':', (string) $key, 2);
            $normalized[$group][$tag] = $values;
        }

        return $normalized;
    }
}
