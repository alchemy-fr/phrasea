<?php

declare(strict_types=1);

namespace App\Api\Provider;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\Share;
use App\Repository\Core\ShareRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\FileUrlResolver;
use App\Service\Share\ShareAttachmentResolver;
use App\Service\Share\ShareRenditionUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements ProviderInterface<Response>
 */
final class ShareAttachmentProvider implements ProviderInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FileUrlResolver $fileUrlResolver,
        private readonly ShareRepository $shareRepository,
        private readonly ShareAttachmentResolver $attachmentResolver,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object
    {
        $item = $this->shareRepository->find((string) $uriVariables['id']);
        // A share protected by a password gives no permalink, whoever asks
        if (!$item instanceof Share || $item->getHasPassword()) {
            return $this->createNotFoundResponse();
        }

        if (!$this->security->isGranted(AbstractVoter::READ, $item)) {
            return $this->createNotFoundResponse();
        }

        $attachment = $this->em->find(AssetAttachment::class, (string) $uriVariables['attachment']);
        if (!$attachment instanceof AssetAttachment) {
            return $this->createNotFoundResponse();
        }

        $belongsToShare = false;
        foreach ($item->getDeliverableAssets() as $asset) {
            if ($attachment->getAsset()?->getId() === $asset->getId()) {
                $belongsToShare = true;
                break;
            }
        }

        if (!$belongsToShare) {
            return $this->createNotFoundResponse();
        }

        $file = $this->attachmentResolver->getSharedRendition($item, $attachment)?->getFile();
        if (!ShareRenditionUrlGenerator::isServable($file)
            || null === $url = $this->fileUrlResolver->resolveUrl($file)) {
            return $this->createNotFoundResponse();
        }

        return new RedirectResponse($url);
    }

    private function createNotFoundResponse(): Response
    {
        return new Response('', Response::HTTP_NOT_FOUND);
    }
}
