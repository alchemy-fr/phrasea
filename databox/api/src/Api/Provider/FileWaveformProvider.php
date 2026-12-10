<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Core\File;
use App\Security\Voter\AbstractVoter;
use App\Service\Waveform\FileWaveformManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * The waveform of a file, `{duration, peaks}`: null (404) while it is not computed,
 * or when the content of the file is refused.
 *
 * @implements ProviderInterface<JsonResponse>
 */
final class FileWaveformProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FileWaveformManager $fileWaveformManager,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        $file = $this->em->find(File::class, (string) $uriVariables['id']);
        if (!$file instanceof File) {
            return null;
        }

        $this->denyAccessUnlessGranted(AbstractVoter::READ, $file);

        $waveform = $this->fileWaveformManager->getWaveform($file);

        return null !== $waveform ? new JsonResponse($waveform->toArray()) : null;
    }
}
