<?php

declare(strict_types=1);

namespace App\Service\Asset\Attribute;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Attribute\AttributeInterface;
use App\Elasticsearch\Mapping\FieldNameResolver;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Notification\ExceptionNotifier;
use App\Notification\UserNotifyableException;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Repository\Core\AttributeRepository;
use App\Security\Voter\AttributeDefinitionVoter;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use App\Service\Asset\Attribute\Index\AttributeIndex;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Cache\CacheInterface;

readonly class AttributesResolver
{
    private CacheInterface $definitionPermissionCache;

    public function __construct(
        private EntityManagerInterface $em,
        private FieldNameResolver $fieldNameResolver,
        private FallbackResolver $fallbackResolver,
        private Security $security,
        private ExceptionNotifier $exceptionNotifier,
        private AssetPolicyManager $assetPolicyManager,
        TemporaryCacheFactory $cacheFactory,
    ) {
        $this->definitionPermissionCache = $cacheFactory->createCache();
    }

    /**
     * With $applyPermissions, only the attributes the user may see: the definitions they may not
     * read and the ones the asset policies hide from them for this asset are left out. The user is
     * the current one by default; the index of the current user is kept on the asset, which the
     * asset name, its groups and its output all read.
     *
     * @param JwtUser|null $user The user the permissions apply to, in place of the current one
     *                           (export worker…)
     */
    public function resolveAssetAttributes(Asset $asset, bool $applyPermissions, ?JwtUser $user = null): AttributeIndex
    {
        if ($applyPermissions && null === $user && $asset->attributesIndex) {
            return $asset->attributesIndex;
        }

        /** @var AttributeRepository $attributeRepository */
        $attributeRepository = $this->em->getRepository(Attribute::class);
        $attributes = $attributeRepository->getCachedAssetAttributes($asset->getId());

        $index = $this->buildIndex($attributes);
        $this->resolveFallbacks($asset, $index);

        if ($applyPermissions) {
            $hiddenByPolicy = $this->assetPolicyManager->getPolicyApplicationFilter($asset, $user)->getFilteredAttributes();
            foreach ($index->getDefinitions() as $definitionIndex) {
                $definition = $definitionIndex->getDefinition();
                if (\in_array($definition->getId(), $hiddenByPolicy, true) || !$this->canViewDefinitionAttributes($definition, $user)) {
                    $index->removeDefinition($definition->getId());
                }
            }

            if (null === $user) {
                $asset->attributesIndex = $index;
            }
        }

        return $index;
    }

    /**
     * The decision only depends on the definition policy and the user,
     * so it is taken once per definition and request instead of once per asset.
     */
    private function canViewDefinitionAttributes(AttributeDefinition $definition, ?JwtUser $user): bool
    {
        $userIdentifier = null !== $user ? $user->getUserIdentifier() : $this->security->getUser()?->getUserIdentifier();

        return $this->definitionPermissionCache->get(
            $definition->getId().'_'.($userIdentifier ?? '_anon'),
            fn (): bool => null !== $user
                ? $this->security->isGrantedForUser($user, AttributeDefinitionVoter::VIEW_ATTRIBUTES, $definition)
                : $this->security->isGranted(AttributeDefinitionVoter::VIEW_ATTRIBUTES, $definition)
        );
    }

    /**
     * @param Attribute[] $attributes
     */
    public function buildIndex(array $attributes): AttributeIndex
    {
        $index = new AttributeIndex();
        foreach ($attributes as $attribute) {
            $index->addAttribute($attribute);
        }

        return $index;
    }

    private function resolveFallbacks(Asset $asset, AttributeIndex $attributes): void
    {
        /** @var AttributeDefinitionRepository $definitionRepository */
        $definitionRepository = $this->em->getRepository(AttributeDefinition::class);
        $fbDefinitions = $definitionRepository->getWorkspaceFallbackDefinitions($asset->getWorkspaceId());

        foreach ($fbDefinitions as $definition) {
            $fallbacks = $definition->getFallback();
            if (null === $fallbacks) {
                continue;
            }

            // The resolver skips disabled definitions, empty templates and definitions
            // already holding a value, and indexes the attributes it creates itself.
            foreach (array_keys($fallbacks) as $locale) {
                try {
                    $this->fallbackResolver->resolveAttrFallback(
                        $asset,
                        (string) $locale,
                        $definition,
                        $attributes
                    );
                } catch (\Throwable $e) {
                    if ($e instanceof UserNotifyableException) {
                        $this->exceptionNotifier->notifyException($e);
                        continue;
                    }

                    throw $e;
                }
            }
        }
    }

    /**
     * @param Attribute[]                 $attributes
     * @param array<string, list<string>> $highlights the Elasticsearch highlights by field
     */
    public function assignHighlight(array $attributes, array $highlights): void
    {
        foreach ($attributes as $attribute) {
            $locale = $attribute->getLocale() ?? AttributeInterface::NO_LOCALE;
            $definition = $attribute->getDefinition();
            $f = $this->fieldNameResolver->getFieldNameFromDefinition($definition);

            $fieldName = sprintf('%s.%s.%s', AttributeInterface::ATTRIBUTES_FIELD, $locale, $f);

            if ($h = ($highlights[$fieldName] ?? null)) {
                if ($definition->isMultiple()) {
                    $v = $attribute->getValue();
                    foreach ($h as $hlValue) {
                        if (preg_replace('#\[hl](.*)\[/hl]#', '$1', (string) $hlValue) === $v) {
                            $attribute->setHighlight($hlValue);
                            break;
                        }
                    }
                } else {
                    $attribute->setHighlight(reset($h));
                }
            }
        }
    }
}
