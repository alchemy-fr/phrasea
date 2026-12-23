<?php

declare(strict_types=1);

namespace App\Tests\Functional\PerfDataset;

use App\PerfDataset\DatasetSchema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The generator writes rows without the ORM: this test is what ties it to the mapping.
 *
 * It fails as soon as an entity, a join table or a column is added, renamed or removed
 * without DatasetSchema (and the writer of the table) following.
 */
final class PerfDatasetSchemaTest extends KernelTestCase
{
    public function testEveryMappedTableIsGeneratedOrExcluded(): void
    {
        $mapped = array_keys(self::mappedColumns());

        $this->assertSame([], array_values(array_diff($mapped, array_keys(DatasetSchema::COLUMNS), DatasetSchema::EXCLUDED_TABLES)), 'Mapped tables the generator neither fills nor excludes');
        $this->assertSame([], array_values(array_diff(array_keys(DatasetSchema::COLUMNS), $mapped)), 'Generated tables that are not mapped any more');
        $this->assertSame([], array_values(array_intersect(array_keys(DatasetSchema::COLUMNS), DatasetSchema::EXCLUDED_TABLES)));
        $this->assertSame([], array_values(array_diff(DatasetSchema::HOT_TABLES, array_keys(DatasetSchema::COLUMNS))));
    }

    public function testEveryMappedColumnIsGenerated(): void
    {
        $mapped = self::mappedColumns();

        foreach (DatasetSchema::COLUMNS as $table => $columns) {
            $expected = array_keys($mapped[$table] ?? []);
            $generated = [...$columns, ...(DatasetSchema::IDENTITY_COLUMNS[$table] ?? [])];
            sort($expected);
            sort($generated);

            $this->assertSame($expected, $generated, sprintf('Columns of "%s"', $table));
        }
    }

    public function testColumnsLeftNullAreNullable(): void
    {
        $mapped = self::mappedColumns();

        foreach ([...array_keys(DatasetSchema::NULL_COLUMNS), ...array_keys(DatasetSchema::DEFERRED_COLUMNS)] as $table) {
            foreach ([...(DatasetSchema::NULL_COLUMNS[$table] ?? []), ...(DatasetSchema::DEFERRED_COLUMNS[$table] ?? [])] as $column) {
                $this->assertArrayHasKey($column, $mapped[$table] ?? [], sprintf('"%s"."%s" is not mapped', $table, $column));
                $this->assertFalse($mapped[$table][$column], sprintf('"%s"."%s" is NOT NULL: it cannot be left empty', $table, $column));
            }
        }
    }

    /**
     * @return array<string, array<string, bool>> table => column => NOT NULL
     */
    private static function mappedColumns(): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $schema = new SchemaTool($em)->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());

        $tables = [];
        foreach ($schema->getTables() as $table) {
            foreach ($table->getColumns() as $column) {
                $tables[$table->getName()][$column->getName()] = $column->getNotnull();
            }
        }

        return $tables;
    }
}
