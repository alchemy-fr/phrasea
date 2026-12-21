<?php

declare(strict_types=1);

namespace App\Command;

use App\Attribute\Version\AttributeVersionPurger;
use App\Entity\Core\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:attribute-versions:purge', 'Delete the attribute versions older than the retention delay of their workspace, and every version of the workspaces whose attribute history is turned off')]
final class PurgeAttributeVersionsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeVersionPurger $purger,
    ) {
        parent::__construct();
    }

    public function __invoke(OutputInterface $output): int
    {
        $workspaces = $this->em->createQueryBuilder()
            ->select('w')
            ->from(Workspace::class, 'w')
            ->getQuery()
            ->toIterable();

        $total = 0;
        /** @var Workspace $workspace */
        foreach ($workspaces as $workspace) {
            $workspaceId = $workspace->getId();
            if (!$workspace->isAttributeHistoryEnabled()) {
                $deleted = $this->purger->purge($workspaceId);
                $reason = 'history turned off';
            } elseif (($days = $workspace->getAttributeHistoryRetentionDelay()) > 0) {
                $deleted = $this->purger->purge($workspaceId, createdBefore: new \DateTimeImmutable(sprintf('-%d days', $days)));
                $reason = sprintf('older than %d days', $days);
            } else {
                continue;
            }

            if ($deleted > 0) {
                $output->writeln(sprintf('Workspace %s: %d attribute versions deleted (%s).', $workspaceId, $deleted, $reason));
            }
            $total += $deleted;
        }

        $output->writeln(sprintf('%d attribute versions deleted.', $total));

        return Command::SUCCESS;
    }
}
