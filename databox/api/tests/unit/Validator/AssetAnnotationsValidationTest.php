<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use Alchemy\CoreBundle\Fixture\Faker\ImageUrlFaker;
use App\Api\Model\Input\Attribute\AttributeInput;
use App\Entity\Basket\BasketAsset;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\File;
use App\Entity\Traits\AssetAnnotationsInterface;
use App\Fixture\Faker\AssetAnnotationsFaker;
use App\Fixture\ImageSubject\AssetImageSubjects;
use App\Fixture\ImageSubject\ImageSubjectCatalog;
use App\Tests\Unit\Fixture\ImageSubjectCatalogTest;
use Faker\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class AssetAnnotationsValidationTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function getAnnotatedClasses(): array
    {
        return [
            'attribute' => [Attribute::class, 'assetAnnotations'],
            'basket_asset' => [BasketAsset::class, 'assetAnnotations'],
            'attribute_input' => [AttributeInput::class, 'annotations'],
        ];
    }

    #[DataProvider('getAnnotatedClasses')]
    public function testFakerAnnotationsAreValid(string $class, string $property): void
    {
        $imageUrlFaker = $this->createStub(ImageUrlFaker::class);
        $imageUrlFaker->method('getImageOrigin')->willReturn([
            'theme' => 'sample',
            'orientation' => 'landscape',
            'variant' => 1,
            'width' => 1000,
            'height' => 563,
            'lock' => 5,
        ]);
        $faker = new AssetAnnotationsFaker(
            Factory::create(),
            new AssetImageSubjects($imageUrlFaker, new ImageSubjectCatalog(['sample' => ImageSubjectCatalogTest::SAMPLE_IMAGES])),
        );
        $file = new File();
        $file->setPath('sample.jpg');
        $asset = new Asset();
        $asset->setSource($file);

        $annotations = [
            'cue' => $faker->assetAnnotationsCue(),
            'rect' => $faker->imageAnnotations($asset, 0, AssetAnnotationsInterface::TYPE_RECTANGLE),
            'circle' => $faker->imageAnnotations($asset, 1, AssetAnnotationsInterface::TYPE_CIRCLE),
            'target' => $faker->imageAnnotations($asset, 0, AssetAnnotationsInterface::TYPE_TARGET),
        ];
        foreach ($annotations as $type => $value) {
            $violations = $this->validator->validatePropertyValue($class, $property, $value);
            $this->assertCount(0, $violations, sprintf('%s: %s', $type, $violations));
        }
    }

    #[DataProvider('getAnnotatedClasses')]
    public function testListOfAnnotationsIsValid(string $class, string $property): void
    {
        $violations = $this->validator->validatePropertyValue($class, $property, [
            ['type' => 'cue', 't' => 1.5],
            ['type' => 'rect', 'x' => 0.1, 'y' => 0.2, 'w' => 0.3, 'h' => 0.4],
            ['type' => 'face', 'x' => 0.5, 'y' => 0.1, 'w' => 0.2, 'h' => 0.3],
        ]);

        $this->assertCount(0, $violations, (string) $violations);
    }

    #[DataProvider('getAnnotatedClasses')]
    public function testNullIsValid(string $class, string $property): void
    {
        $this->assertCount(0, $this->validator->validatePropertyValue($class, $property, null));
    }

    #[DataProvider('getAnnotatedClasses')]
    public function testInvalidAnnotationIsRejected(string $class, string $property): void
    {
        $violations = $this->validator->validatePropertyValue($class, $property, [
            ['type' => 'cue', 't' => 1.5],
            ['type' => 'unknown'],
            ['t' => 2],
        ]);

        $this->assertCount(2, $violations, (string) $violations);
        $this->assertSame('[1][type]', $violations->get(0)->getPropertyPath());
        $this->assertSame('[2][type]', $violations->get(1)->getPropertyPath());
    }

    #[DataProvider('getAnnotatedClasses')]
    public function testSingleAnnotationObjectIsRejected(string $class, string $property): void
    {
        $violations = $this->validator->validatePropertyValue($class, $property, [
            'type' => 'cue',
            't' => 1.5,
        ]);

        $this->assertGreaterThan(0, $violations->count());
    }
}
