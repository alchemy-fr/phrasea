<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\Attribute\AttributeReviewInput;
use App\Attribute\AttributeSuggestionReviewer;
use App\Entity\Core\Attribute;
use App\Security\Voter\AbstractVoter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Accepts or declines a suggestion, with the right to edit the attribute.
 *
 * @implements ProcessorInterface<AttributeReviewInput, Attribute|null>
 */
final class AttributeReviewProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeSuggestionReviewer $reviewer,
    ) {
    }

    /**
     * @param AttributeReviewInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ?Attribute
    {
        $attribute = DoctrineUtil::findStrict($this->em, Attribute::class, (string) $uriVariables['id'], throw404: true);
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $attribute);

        $this->reviewer->review([$attribute], (string) $data->decision, $this->getUserOrOAuthClient()?->getId());

        // Accepting the suggestion of a value the asset already has removes it
        return $this->em->contains($attribute) ? $attribute : null;
    }
}
