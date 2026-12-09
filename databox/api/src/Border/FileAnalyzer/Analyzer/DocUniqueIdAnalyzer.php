<?php

declare(strict_types=1);

namespace App\Border\FileAnalyzer\Analyzer;

use App\Border\FileAnalyzer\AbstractAnalyzer;
use App\Border\FileAnalyzer\Dto\AnalysisOutput;
use App\Border\FileAnalyzer\Dto\LogLevelEnum;
use App\Entity\Core\File;
use App\Repository\Core\FileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
final readonly class DocUniqueIdAnalyzer extends AbstractAnalyzer
{
    public const string NAME = 'doc_unique_id';

    private const string TYPE_DUPLICATE_DOC_UNIQUE_ID = 'duplicate_doc_unique_id';

    /**
     * The metadata tags carrying a document unique id, used as the default for both
     * `read_from` and `write_to`.
     */
    final public const array TAGS = [
        'XMP-exif:ImageUniqueID',
        'SigmaRaw:ImageUniqueID',
        'IPTC:UniqueDocumentID',
        'ExifIFD:ImageUniqueID',
        'Canon:ImageUniqueID',
        'XMP-xmpMM:DocumentID',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private FileRepository $fileRepository,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        // @formatter:off
        $builder
            ->arrayNode('read_from')
                ->defaultValue(self::TAGS)
                ->scalarPrototype()
                ->end()
            ->end()
            ->booleanNode('write')
                ->info('Store the document unique id in the file overridden metadata, so that it is embedded into renditions and exports.')
                ->defaultTrue()
            ->end()
            ->arrayNode('write_to')
                ->defaultValue(self::TAGS)
                ->scalarPrototype()
                ->end()
            ->end()
            ->booleanNode('treatDuplicateAsError')
                ->info('Deprecated and ignored: a duplicate is always reported as a critical message.')
                ->setDeprecated('alchemy/databox', '4.0', 'The "%node%" option is deprecated and ignored.')
            ->end()
            ->booleanNode('findDuplicates')
                ->defaultTrue()
            ->end()
            ->integerNode('duplicatesLimit')
                ->info('The maximum number of duplicates to check for. If more than this number of duplicates are found, only the first N will be returned.')
                ->defaultValue(10)
            ->end()
            ->booleanNode('generate')
                ->defaultTrue()
            ->end()
        ;
        // @formatter:on
    }

    /**
     * @param array<string, mixed> $config
     */
    public function analyzeFile(File $file, ?string $path, array $config): AnalysisOutput
    {
        $output = new AnalysisOutput();

        if (null === $file->getMetadata()) {
            throw new \InvalidArgumentException(sprintf('File %s has no metadata. Please ensure a Readmeta integration is processed before File Analyzer.', $file->getId()));
        }

        $data = [];

        $duid = null;
        foreach ($config['read_from'] as $key) {
            if (!empty($values = $file->getMetadataNameValues($key))) {
                if (1 === count($values)) {
                    $candidate = $this->sanitizeXmpUuid((string) array_first($values));
                    if (Uuid::isValid($candidate)) {
                        $duid = $candidate;
                        $file->setDocUniqueId($duid);
                        $data['found_in'] = $key;
                        break;
                    }
                }
            }
        }

        if (null !== $duid && $config['findDuplicates']) {
            $existingFiles = $this->fileRepository->findDuplicatesByDocUniqueId($file, $config['duplicatesLimit']);
            if (!empty($existingFiles)) {
                foreach ($existingFiles as $f) {
                    $output->addDuplicate($f->getId());
                }

                $output->addMessage(LogLevelEnum::Critical, self::TYPE_DUPLICATE_DOC_UNIQUE_ID, [
                    'count' => count($existingFiles),
                    'limit' => $config['duplicatesLimit'],
                ]);
            }
        }

        if ($config['generate'] && null === $duid) {
            $data['new'] = true;
            $duid = Uuid::uuid4()->toString();
        }

        $data['duid'] = $duid;
        $file->setDocUniqueId($duid);

        if ($config['write']) {
            foreach ($config['write_to'] as $key) {
                if (null === $duid) {
                    $file->removeMetadataValue($key);
                } else {
                    $file->setMetadataValue($key, $duid);
                }
            }
        }

        $this->em->persist($file);

        $output->setData($data);

        return $output;
    }

    private function sanitizeXmpUuid(string $uuid): string
    {
        return str_replace('xmp.did:', '', $uuid);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function requiresFileContent(File $file, array $config): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function validateConfiguration(array $config): void
    {
    }

    protected function getDocumentationHeader(): string
    {
        return <<<HEADER
        This analyzer checks for a unique identifier in the file's metadata.
        If you enable this analyzer, the `File Analyzer` integration must have a `Read Metadata` integration processed before it.
        HEADER;
    }
}
