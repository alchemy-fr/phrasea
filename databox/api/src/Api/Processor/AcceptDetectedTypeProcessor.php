<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Core\Asset;
use App\Security\Voter\AssetVoter;
use App\Service\Asset\QuarantineResolver;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Gives the source file of a quarantined asset, refused by the content check,
 * the MIME type detected from its content and the extension of this type, then
 * checks it again. Nothing is bypassed: the check decides whether the asset
 * leaves the quarantine.
 *
 * @implements ProcessorInterface<Asset, Asset>
 */
final class AcceptDetectedTypeProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly QuarantineResolver $quarantineResolver,
    ) {
    }

    /**
     * @param Asset $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Asset
    {
        $this->denyAccessUnlessGranted(AssetVoter::READ, $data);
        $this->denyAccessUnlessGranted(AssetVoter::QUARANTINE, $data);

        $reason = $this->quarantineResolver->checkAcceptDetectedTypeEligibility($data);
        if (null !== $reason) {
            throw new BadRequestHttpException(sprintf('The detected type of this asset cannot be accepted: %s', $reason));
        }

        $reason = $this->quarantineResolver->acceptDetectedType($data);
        if (null !== $reason) {
            throw new BadRequestHttpException(sprintf('The detected type is accepted, but the check of this asset cannot be rerun: %s', $reason));
        }

        return $data;
    }
}
