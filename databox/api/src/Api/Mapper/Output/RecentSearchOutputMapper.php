<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use App\Api\Model\Output\RecentSearchOutput;
use App\Entity\SavedSearch\RecentSearch;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: RecentSearchOutput::class)]
class RecentSearchOutputMapper implements OutputMapperInterface
{
    public function supports(object $data): bool
    {
        return $data instanceof RecentSearch;
    }

    /**
     * @param RecentSearch $data
     */
    public function map(object $data, array $context = []): object
    {
        $output = new RecentSearchOutput();
        $output->setId($data->getId());
        $output->data = $data->getData();
        $output->usedAt = $data->getUsedAt();

        return $output;
    }
}
