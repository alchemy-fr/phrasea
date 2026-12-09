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
 * Checks and analyzes again the source file of a quarantined asset. Nothing is
 * bypassed: the asset stays quarantined until the analysis accepts its file.
 *
 * @implements ProcessorInterface<Asset, Asset>
 */
final class RerunQuarantineAnalysisProcessor implements ProcessorInterface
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

        $reason = $this->quarantineResolver->checkRerunAnalysisEligibility($data)
            ?? $this->quarantineResolver->rerunAnalysis($data);
        if (null !== $reason) {
            throw new BadRequestHttpException(sprintf('The analysis of this asset cannot be rerun: %s', $reason));
        }

        return $data;
    }
}
