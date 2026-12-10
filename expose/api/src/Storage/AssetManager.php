<?php

declare(strict_types=1);

namespace App\Storage;

use ApiPlatform\Validator\ValidatorInterface;
use App\Entity\Asset;
use App\Entity\Publication;
use App\Entity\SubDefinition;
use App\Repository\SubDefinitionRepository;
use App\Security\Voter\PublicationVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AssetManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createAsset(
        Publication $publication,
        string $path,
        string $mimeType,
        string $originalName,
        int $size,
        array $options = [],
    ): Asset {
        $asset = new Asset();
        $asset->setPath($path);
        $asset->setMimeType($mimeType);
        $asset->setOriginalName($originalName);
        $asset->setSize($size);

        $asset->setPublication($publication);
        if (isset($options['position'])) {
            $asset->setPosition((int) $options['position']);
        }

        if (isset($options['slug'])) {
            $asset->setSlug($options['slug']);
        }

        if (isset($options['title'])) {
            $asset->setTitle($options['title']);
        }

        if (isset($options['description'])) {
            $asset->setDescription($options['description']);
        }

        if (isset($options['translations'])) {
            $asset->setTranslations($options['translations']);
        }

        if (isset($options['asset_id'])) {
            $asset->setAssetId($options['asset_id']);
        }

        if (isset($options['tracking_id'])) {
            $asset->setTrackingId($options['tracking_id']);
        }

        if ($options['use_as_cover'] ?? false) {
            $publication->setCover($asset);
        }
        if ($options['use_as_package'] ?? false) {
            $publication->setPackage($asset);
        }
        if (isset($options['lat'])) {
            $asset->setLat((float) $options['lat']);
        }
        if (isset($options['lng'])) {
            $asset->setLng((float) $options['lng']);
        }
        if (isset($options['altitude'])) {
            $asset->setAltitude((float) $options['altitude']);
        }
        if (isset($options['webVTT'])) {
            $asset->setWebVTT($options['webVTT']);
        }
        if (isset($options['clientAnnotations'])) {
            $asset->setClientAnnotations($options['clientAnnotations']);
        }
        if (isset($options['waveform'])) {
            $asset->setWaveform(self::decodeWaveform($options['waveform']));
        }

        // Built from raw request data by custom controllers, which API Platform does not validate.
        $this->validator->validate($asset);

        $this->em->persist($publication);
        $this->em->persist($asset);
        $this->em->flush();

        return $asset;
    }

    /**
     * @param callable(Asset): bool $canDelete whether to remove the asset or to leave it out;
     *                                         throws to abort before anything is removed
     */
    public function deleteByAssetId(string $assetId, callable $canDelete): void
    {
        $assets = $this->em->getRepository(Asset::class)
            ->findBy([
                'assetId' => $assetId,
            ]);

        $assets = array_filter($assets, $canDelete);

        foreach ($assets as $asset) {
            $this->em->remove($asset);
        }

        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createSubDefinition(
        Asset $asset,
        string $name,
        string $path,
        string $mimeType,
        int $size,
        array $options = [],
    ): SubDefinition {
        /** @var SubDefinitionRepository $subDefinitionRepository */
        $subDefinitionRepository = $this->em->getRepository(SubDefinition::class);
        $existingSubDef = $subDefinitionRepository->findSubDefinitionByType($asset, $name);

        if ($existingSubDef instanceof SubDefinition) {
            throw new BadRequestHttpException(sprintf('Sub definition named "%s" already exists for this asset', $name));
        }

        $subDefinition = new SubDefinition();
        $subDefinition->setName($name);
        $subDefinition->setPath($path);
        $subDefinition->setMimeType($mimeType);
        $subDefinition->setSize($size);
        $subDefinition->setAsset($asset);

        if (isset($options['clientAnnotations'])) {
            $subDefinition->setClientAnnotations($options['clientAnnotations']);
        }
        if (isset($options['waveform'])) {
            $subDefinition->setWaveform(self::decodeWaveform($options['waveform']));
        }

        if ($options['use_as_preview'] ?? false) {
            $asset->setPreviewDefinition($subDefinition);
        }
        if ($options['use_as_poster'] ?? false) {
            $asset->setPosterDefinition($subDefinition);
        }
        if ($options['use_as_thumbnail'] ?? false) {
            $asset->setThumbnailDefinition($subDefinition);
        }

        $this->validator->validate($subDefinition);

        $this->em->persist($subDefinition);
        $this->em->flush();

        return $subDefinition;
    }

    /**
     * The waveform of an audio file, as sent with it: decoded by the JSON requests, a JSON string
     * in a multipart form. Its content is checked by the validation of the entity.
     *
     * @return array<mixed>
     */
    private static function decodeWaveform(mixed $waveform): array
    {
        if (is_string($waveform)) {
            try {
                $waveform = json_decode($waveform, true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new BadRequestHttpException(sprintf('Invalid "waveform": %s', $e->getMessage()), $e);
            }
        }
        if (!is_array($waveform)) {
            throw new BadRequestHttpException('Invalid "waveform": an object with "duration" and "peaks" is expected');
        }

        return $waveform;
    }

    public function getPublicationWithEditGrant(string $id): Publication
    {
        $publication = $this->em->find(Publication::class, $id);
        if (!$publication) {
            throw new NotFoundHttpException(sprintf('Publication %s not found', $id));
        }

        if (!$this->security->isGranted(PublicationVoter::EDIT, $publication)) {
            throw new AccessDeniedHttpException('Cannot add asset to publication (no edit permission)');
        }

        return $publication;
    }

    public function findAsset(string $id): Asset
    {
        $asset = $this->em->find(Asset::class, $id);
        if (!$asset instanceof Asset) {
            throw new NotFoundHttpException(sprintf('Asset "%s" not found', $id));
        }

        return $asset;
    }
}
