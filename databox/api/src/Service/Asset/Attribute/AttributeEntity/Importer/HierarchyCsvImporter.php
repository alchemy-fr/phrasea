<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute\AttributeEntity\Importer;

use App\Attribute\Hierarchy\EntityHierarchyImporter;
use App\Entity\Core\EntityList;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The hierarchy CSV (see EntityHierarchyImporter) as an import format, run in the background as the other ones.
 *
 * The rows that cannot be applied are skipped, as reported beforehand by the dry run of the hierarchy-import
 * endpoint; a file of which no row applies is rejected with their reasons.
 */
#[AsTaggedItem(index: self::FORMAT)]
final readonly class HierarchyCsvImporter implements AttributeEntityImporterInterface
{
    public const string FORMAT = 'hierarchy_csv';

    public function __construct(
        private EntityHierarchyImporter $importer,
    ) {
    }

    public function validate(EntityList $entityList, string $data, ?string $defaultLocale = null): void
    {
        if (!$entityList->isHierarchy()) {
            throw new BadRequestHttpException('The list is not a hierarchy');
        }

        $report = $this->importer->import($entityList, $data, true);
        if (0 === $report['applied']) {
            throw new BadRequestHttpException(sprintf("No row can be applied:\n%s", implode("\n", array_map(fn (array $r): string => sprintf('Line %d (%s): %s', $r['line'], $r['entity'] ?? '—', $r['reason']), $report['rejected']))));
        }
    }

    public function import(EntityList $entityList, string $data, ?string $defaultLocale = null, ?\Closure $onProgress = null): void
    {
        $this->importer->import($entityList, $data, false, $onProgress);
    }
}
