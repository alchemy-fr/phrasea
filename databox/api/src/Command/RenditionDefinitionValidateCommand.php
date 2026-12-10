<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Lists the rendition definitions stored in database that the validation now refuses:
 * they are left as they are, but saving them again would fail until they are fixed.
 */
#[AsCommand(
    name: 'app:rendition-definition:validate',
    description: 'List the rendition definitions that do not pass the validation',
)]
final class RenditionDefinitionValidateCommand extends Command
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('ID or slug of the workspace to check (all the workspaces by default)')]
        ?string $workspace = null,
    ): int {
        $queryBuilder = $this->em->getRepository(RenditionDefinition::class)
            ->createQueryBuilder('d')
            ->innerJoin('d.workspace', 'w')
            ->addOrderBy('w.name', 'ASC')
            ->addOrderBy('w.id', 'ASC')
            ->addOrderBy('d.name', 'ASC')
            ->addOrderBy('d.id', 'ASC');
        if (null !== $workspace) {
            $queryBuilder
                ->andWhere('d.workspace = :workspace')
                ->setParameter('workspace', $this->getWorkspace($workspace));
        }

        $checked = 0;
        $invalid = 0;
        foreach ($queryBuilder->getQuery()->toIterable() as $definition) {
            assert($definition instanceof RenditionDefinition);
            ++$checked;

            $violations = $this->validator->validate($definition);
            if (count($violations) > 0) {
                ++$invalid;
                $io->section(sprintf(
                    'Workspace "%s" (%s), rendition definition "%s" (%s)',
                    $definition->getWorkspace()?->getName(),
                    $definition->getWorkspaceId(),
                    $definition->getName(),
                    $definition->getId(),
                ));
                foreach ($violations as $violation) {
                    $path = $violation->getPropertyPath();
                    $io->writeln(('' !== $path ? $path.': ' : '').$violation->getMessage());
                }
            }

            if (0 === $checked % self::BATCH_SIZE) {
                $this->em->clear();
            }
        }

        $summary = sprintf('%d rendition definition(s) checked, %d invalid', $checked, $invalid);
        if ($invalid > 0) {
            $io->error($summary);

            return Command::FAILURE;
        }

        $io->success($summary);

        return Command::SUCCESS;
    }

    private function getWorkspace(string $reference): Workspace
    {
        $repository = $this->em->getRepository(Workspace::class);
        $workspace = Uuid::isValid($reference)
            ? $repository->find($reference)
            : $repository->findOneBy(['slug' => $reference]);

        if (!$workspace instanceof Workspace) {
            throw new \InvalidArgumentException(sprintf('Workspace "%s" not found', $reference));
        }

        return $workspace;
    }
}
