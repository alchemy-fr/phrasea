<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Elasticsearch\AQL\DocumentTextAnalyzer;
use Elastica\Index;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The PHP evaluation of the attribute filter rules (see AttributeFilterRuleParityTest) analyzes the
 * text values as the analyzers of the asset index do. Only the analyzers of the index are used: its
 * documents do not matter.
 */
final class DocumentTextAnalyzerParityTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * The terms of the analyzers of the asset index, as Elasticsearch and the PHP evaluation give them.
     */
    #[DataProvider('getAnalyzedValues')]
    public function testAnalyzersGiveTheTermsOfElasticsearch(string $analyzer, string $value): void
    {
        /** @var Index $index */
        $index = self::getContainer()->get('fos_elastica.index.asset');
        $expected = array_values(array_unique(array_map(
            static fn (array $token): string => $token['token'],
            $index->analyze(['analyzer' => $analyzer, 'text' => $value]),
        )));
        sort($expected);

        $terms = array_map(strval(...), array_keys(DocumentTextAnalyzer::indexTerms($analyzer, [$value])));
        sort($terms);

        $this->assertSame($expected, $terms, $value);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getAnalyzedValues(): iterable
    {
        foreach ([
            'Le Château de Paris',
            'L\'été à Paris, aujourd\'hui',
            'Qu’il fît beau',
            'John\'s car isn\'t red',
            'v1.2_beta release-candidate',
            'foo.bar1 3.14 1,000 a:b __x x_',
            'ŒUVRES complètes ÆON Øresund straße Łódź',
            'Résumé final-2024.pdf',
            'e-mail: someone@example.com « quoted » — done…',
            'ABC123def 12ab',
            '',
        ] as $value) {
            foreach ([DocumentTextAnalyzer::TEXT, DocumentTextAnalyzer::STANDARD] as $analyzer) {
                yield $analyzer.': '.$value => [$analyzer, $value];
            }
        }
    }
}
