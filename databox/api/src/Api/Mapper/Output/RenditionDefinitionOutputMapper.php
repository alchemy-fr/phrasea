<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Api\Model\Output\RenditionDefinitionOutput;
use App\Api\Traits\UserLocaleTrait;
use App\Entity\Core\RenditionDefinition;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\RenditionDefinitionVoter;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: RenditionDefinitionOutput::class)]
class RenditionDefinitionOutputMapper implements OutputMapperInterface
{
    use GroupsHelperTrait;
    use SecurityAwareTrait;
    use UserLocaleTrait;

    public function supports(object $data): bool
    {
        return $data instanceof RenditionDefinition;
    }

    /**
     * @param RenditionDefinition $data
     */
    public function map(object $data, array $context = []): object
    {
        $output = new RenditionDefinitionOutput();
        $output->setCreatedAt($data->getCreatedAt());
        $output->setUpdatedAt($data->getUpdatedAt());
        $output->setId($data->getId());
        $output->workspace = $data->getWorkspace();
        $output->policy = $data->getPolicy();
        $output->name = $data->getName();
        $output->displayName = $data->getTranslatedField(RenditionDefinition::TR_FIELD_NAME, $this->getPreferredLocales($data->getWorkspace()), $data->getName());
        $output->parent = $data->getParent();
        $output->download = $data->isDownload();
        $output->substitutable = $data->isSubstitutable();
        $output->writeMetadata = $data->isWriteMetadata();
        $output->metadata = $data->getMetadata() ?: null;
        $output->labels = $data->getLabels();
        $output->translations = $data->getTranslations();
        $output->target = $data->getTarget()->value;
        if ($this->hasGroup([RenditionDefinition::GROUP_LIST, RenditionDefinition::GROUP_READ], $context)) {
            $output->setCapabilities([
                'share' => $this->isGranted(RenditionDefinitionVoter::SHARE, $data),
            ]);
        }

        if ($this->isGranted(RenditionDefinitionVoter::READ_ADMIN, $data)) {
            $output->buildMode = $data->getBuildMode();
            $output->useAsSource = $data->isUseAsSource();
            $output->useAsMain = $data->isUseAsMain();
            $output->useAsPreview = $data->isUseAsPreview();
            $output->useAsThumbnail = $data->isUseAsThumbnail();
            $output->useAsAnimatedThumbnail = $data->isUseAsAnimatedThumbnail();
            $output->buildFirst = $data->isBuildFirst();
            $output->definition = $data->getDefinition();
            $output->priority = $data->getPriority();
            $output->enabled = $data->isEnabled();
            if ($this->isGranted(AbstractVoter::EDIT, $data)) {
                $output->lastErrors = $data->getLastErrors();
            }
        }

        return $output;
    }
}
