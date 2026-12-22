<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute\Type;

use App\Attribute\AttributeInterface;
use App\Attribute\Type\AttributeTypeInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\Workspace;
use App\Http\LocaleContext;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Image\ImageSetManager;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class EntityAttributeTypeTest extends AbstractAttributeTypeTestCase
{
    private const string ENTITY_ID = '17e9152c-fa5f-4f53-83ac-62674f6f6f8d';

    private AttributeEntityRepository&MockObject $repository;
    private Security&MockObject $security;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(AttributeEntityRepository::class);
        $this->security = $this->createMock(Security::class);
    }

    /**
     * The values of these tests have no image: the manager is never asked to load or sign anything.
     */
    public static function createImageSetManager(): ImageSetManager
    {
        return (new \ReflectionClass(ImageSetManager::class))->newInstanceWithoutConstructor();
    }

    protected function getType(): AttributeTypeInterface
    {
        $type = new EntityAttributeType($this->repository, $this->security, self::createImageSetManager());
        $type->setLocaleContext(new LocaleContext(new RequestStack()));

        return $type;
    }

    #[\Override]
    public static function getDenormalizationCases(): array
    {
        return [
            ...parent::getDenormalizationCases(),
            'empty' => ['', null],
            'single_space' => [' ', null],
            'text_not_converted_yet' => ['Harbour Dress', null],
        ];
    }

    #[\Override]
    public static function getElasticsearchNormalizationCases(): array
    {
        return [
            ...parent::getElasticsearchNormalizationCases(),
            'empty' => ['', null],
            'single_space' => [' ', null],
            'text_not_converted_yet' => ['Harbour Dress', null],
        ];
    }

    #[\Override]
    public static function getValidationCases(): array
    {
        return [
            ...parent::getValidationCases(),
            ['foo', ['Invalid entity ID']],
            ['17e9152c-fa5f-4f53-83ac-62674f6f6f8d', null],
        ];
    }

    public function testTextIsNeverLookedUpAsAnEntityId(): void
    {
        $this->repository->expects($this->never())->method('find');

        $this->assertNull($this->getType()->denormalizeValue('Harbour Dress'));
        $this->assertSame('', $this->getType()->getStringValue('Harbour Dress', 'en'));
    }

    public function testNormalizeValueUsesEntityId(): void
    {
        $entity = $this->createMock(AttributeEntity::class);
        $entity->method('getId')->willReturn('17e9152c-fa5f-4f53-83ac-62674f6f6f8d');

        $this->assertSame('17e9152c-fa5f-4f53-83ac-62674f6f6f8d', $this->getType()->convertToDbValue($entity));
    }

    public function testNormalizeElasticsearchValueReturnsNullWhenEntityIsMissing(): void
    {
        $this->repository->method('find')->willReturn(null);

        $this->assertNull($this->getType()->normalizeElasticsearchValue('17e9152c-fa5f-4f53-83ac-62674f6f6f8d'));
    }

    public function testNormalizeElasticsearchValueBuildsPayloadForApprovedEntity(): void
    {
        $entity = $this->createMock(AttributeEntity::class);
        $entity->method('isApproved')->willReturn(true);
        $entity->method('getTranslations')->willReturn(['fr' => 'Bonjour']);
        $entity->method('getValue')->willReturn('Hello');
        $entity->method('getId')->willReturn('17e9152c-fa5f-4f53-83ac-62674f6f6f8d');
        $entity->method('getSynonyms')->willReturn(['fr' => ['salut']]);
        $entity->method('getBranchIds')->willReturn(['17e9152c-fa5f-4f53-83ac-62674f6f6f8d', 'parent-id']);

        $this->repository->method('find')->willReturn($entity);

        $this->assertEquals([
            'fr' => [
                'id' => '17e9152c-fa5f-4f53-83ac-62674f6f6f8d',
                'branch' => ['17e9152c-fa5f-4f53-83ac-62674f6f6f8d', 'parent-id'],
                'value' => 'Bonjour',
                'synonyms' => ['salut'],
            ],
            AttributeInterface::NO_LOCALE => [
                'id' => '17e9152c-fa5f-4f53-83ac-62674f6f6f8d',
                'branch' => ['17e9152c-fa5f-4f53-83ac-62674f6f6f8d', 'parent-id'],
                'value' => 'Hello',
            ],
        ], $this->getType()->normalizeElasticsearchValue('17e9152c-fa5f-4f53-83ac-62674f6f6f8d'));
    }

    public function testNormalizeElasticsearchValueLeavesOutTheUnknownLocales(): void
    {
        $workspace = new Workspace();
        $workspace->setEnabledLocales(['en', 'fr_FR']);
        $entity = new AttributeEntity();
        $entity->setWorkspace($workspace);
        $entity->setValue('Red');
        // Stored before the locale validation
        $entity->setTranslations(['fr' => 'Rouge', 'fr_FR' => 'Rouge (FR)', 'zz' => 'Spam', 'xx_YY' => 'Spam']);
        $entity->setSynonyms(['_' => ['Crimson'], 'zz' => ['Spam']]);
        $this->repository->method('find')->with(self::ENTITY_ID)->willReturn($entity);

        $branch = $entity->getBranchIds();
        $this->assertEquals([
            'fr' => ['id' => $entity->getId(), 'branch' => $branch, 'value' => 'Rouge'],
            'fr_FR' => ['id' => $entity->getId(), 'branch' => $branch, 'value' => 'Rouge (FR)'],
            AttributeInterface::NO_LOCALE => ['id' => $entity->getId(), 'branch' => $branch, 'value' => 'Red', 'synonyms' => ['Crimson']],
        ], $this->getType()->normalizeElasticsearchValue(self::ENTITY_ID));
    }

    public function testDenormalizeValueShowsApprovedValue(): void
    {
        $this->createEntity(AttributeEntity::STATUS_APPROVED);
        $this->security->expects($this->never())->method('isGranted');

        $this->assertSame('Alice', $this->getType()->denormalizeValue(self::ENTITY_ID)['value']);
    }

    public function testDenormalizeValueHidesPendingValueFromWhoCannotEditIt(): void
    {
        $entity = $this->createEntity(AttributeEntity::STATUS_PENDING);
        $this->security->expects($this->once())->method('isGranted')->with(AbstractVoter::EDIT, $entity)->willReturn(false);

        $denormalized = $this->getType()->denormalizeValue(self::ENTITY_ID);
        $this->assertNull($denormalized['value']);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $denormalized['status']);
    }

    public function testDenormalizeValueShowsPendingValueToWhoCanEditIt(): void
    {
        $entity = $this->createEntity(AttributeEntity::STATUS_PENDING);
        $this->security->expects($this->once())->method('isGranted')->with(AbstractVoter::EDIT, $entity)->willReturn(true);

        $this->assertSame('Alice', $this->getType()->denormalizeValue(self::ENTITY_ID)['value']);
    }

    private function createEntity(int $status): AttributeEntity
    {
        $entity = new AttributeEntity();
        $entity->setWorkspace(new Workspace());
        $entity->setValue('Alice');
        $entity->setStatus($status);
        $this->repository->method('find')->with(self::ENTITY_ID)->willReturn($entity);

        return $entity;
    }
}
