<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\UuidUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\Attribute\AttributeBatchReviewInput;
use App\Attribute\AttributeSuggestionReviewer;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Repository\Core\AttributeRepository;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\AssetVoter;
use App\Security\Voter\AttributeDefinitionVoter;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Accepts or declines several suggestions at once: every suggestion of an asset the user may
 * review, or the given ones (each one needing the right to edit it).
 *
 * @implements ProcessorInterface<AttributeBatchReviewInput, null>
 */
final class AttributeBatchReviewProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttributeSuggestionReviewer $reviewer,
        private readonly AssetPolicyManager $assetPolicyManager,
    ) {
    }

    /**
     * @param AttributeBatchReviewInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $ids = null !== $data->ids ? array_values(array_unique(array_map(
            static fn (string $id): string => UuidUtil::assertValid($id, 'ids'),
            $data->ids,
        ))) : null;
        $assetId = null !== $data->assetId && '' !== $data->assetId ? UuidUtil::assertValid($data->assetId, 'assetId') : null;
        if (null === $assetId && empty($ids)) {
            throw new BadRequestHttpException('Provide "assetId" or "ids"');
        }

        /** @var AttributeRepository $repository */
        $repository = $this->em->getRepository(Attribute::class);

        if (null !== $assetId) {
            $asset = DoctrineUtil::findStrict($this->em, Asset::class, $assetId, throw404: true);
            $this->denyAccessUnlessGranted(AssetVoter::EDIT_ATTRIBUTES, $asset);

            $suggestions = $repository->getAssetAttributeSuggestions($assetId);
            if (null === $ids) {
                // The ones listed to the user
                $hidden = $this->assetPolicyManager->getPolicyApplicationFilter($asset)->getFilteredAttributes();
                $suggestions = array_values(array_filter(
                    $suggestions,
                    fn (Attribute $attribute): bool => !\in_array($attribute->getDefinition()->getId(), $hidden, true)
                        && $this->isGranted(AttributeDefinitionVoter::VIEW_ATTRIBUTES, $attribute->getDefinition())
                        && $this->isGranted(AbstractVoter::EDIT, $attribute),
                ));
            } else {
                $suggestions = array_values(array_filter($suggestions, static fn (Attribute $attribute): bool => \in_array($attribute->getId(), $ids, true)));
            }
        } else {
            /** @var Attribute[] $suggestions */
            $suggestions = $repository->findBy(['id' => $ids]);
        }

        if (null !== $ids) {
            $found = array_map(static fn (Attribute $attribute): string => $attribute->getId(), $suggestions);
            if ([] !== $missing = array_diff($ids, $found)) {
                throw new BadRequestHttpException(sprintf('Suggestion(s) not found: %s', implode(', ', $missing)));
            }
            foreach ($suggestions as $suggestion) {
                $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $suggestion);
            }
        }

        $this->reviewer->review($suggestions, (string) $data->decision, $this->getUserOrOAuthClient()?->getId());

        return null;
    }
}
