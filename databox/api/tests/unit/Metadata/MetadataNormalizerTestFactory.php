<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metadata;

use Alchemy\MetadataManipulatorBundle\MetadataManipulator;
use App\Service\Metadata\MetadataNormalizer;
use App\Service\Metadata\WritableMetadataPolicy;
use PHPExiftool\InformationDumper;
use PHPExiftool\PHPExiftool;
use Psr\Log\NullLogger;

class MetadataNormalizerTestFactory
{
    public static function createManipulator(): MetadataManipulator
    {
        // The directory of the test kernel (alchemy_metadata_manipulator.classes_directory):
        // the tag classes are generated once for both suites.
        $directory = dirname(__DIR__, 3).'/var/cache/test/phpexiftool';
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $phpExiftool = new PHPExiftool($directory);
        if (!$phpExiftool->isClassesGenerated()) {
            $phpExiftool->generateClasses([InformationDumper::LISTOPTION_MWG]);
        }

        return new MetadataManipulator($directory);
    }

    public static function create(?MetadataManipulator $manipulator = null): MetadataNormalizer
    {
        return new MetadataNormalizer(
            $manipulator ?? self::createManipulator(),
            new WritableMetadataPolicy(),
            new NullLogger(),
        );
    }
}
