<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;

/**
 * The terms of an entity list offered to the model, and the matching of the terms it answers.
 */
final class EntityVocabulary
{
    /**
     * A larger list would flood the prompt: it is not offered as a whole.
     */
    final public const int MAX_TERMS = 500;

    final public const string PATH_SEPARATOR = ' > ';

    /**
     * The approved terms by normalized offered label.
     *
     * @var array<string, array{label: string, entity: AttributeEntity}>|null
     */
    private ?array $offered = null;

    /**
     * @param AttributeEntity[]        $approved   the terms offered to the model
     * @param AttributeEntity[]        $pending    the terms waiting for an approval, matched but not offered
     * @param AttributeDefinition|null $definition the attribute receiving the terms, whose hierarchy depths bound them
     */
    public function __construct(
        private readonly EntityList $list,
        private readonly string $language,
        private array $approved,
        private array $pending,
        private readonly bool $allowNew,
        private readonly ?AttributeDefinition $definition = null,
    ) {
    }

    public function getList(): EntityList
    {
        return $this->list;
    }

    /**
     * Whether a term out of the list may be added to it.
     */
    public function isAllowNew(): bool
    {
        return $this->allowNew;
    }

    public function isHierarchical(): bool
    {
        return $this->list->isHierarchy();
    }

    /**
     * Whether the entity may be a value of the attribute.
     */
    public function accepts(AttributeEntity $entity): bool
    {
        return !$entity->isPlaceholder()
            && (null === $this->definition || $this->definition->acceptsHierarchyDepth($entity->getHierarchyDepth()));
    }

    public function isOverflowing(): bool
    {
        return count($this->approved) > self::MAX_TERMS;
    }

    /**
     * @return string[] the distinct labels of the approved terms, in the language of the target: with their path in a
     *                  hierarchical list, the homonyms being followed by their note
     */
    public function getTerms(): array
    {
        return array_column($this->getOffered(), 'label');
    }

    /**
     * The label of a term as it is offered (see getTerms()), or as it would be when it is not loaded (a list too large
     * to be offered); null when the term may not be answered: not approved, or not accepted by the attribute.
     */
    public function getOfferedLabel(AttributeEntity $entity): ?string
    {
        foreach ($this->getOffered() as $offered) {
            if ($offered['entity']->getId() === $entity->getId()) {
                return $offered['label'];
            }
        }

        if (AttributeEntity::STATUS_APPROVED !== $entity->getStatus() || !$this->accepts($entity)) {
            return null;
        }
        $label = $this->getLabel($entity);
        if ('' === $label) {
            return null;
        }

        return $this->isHierarchical() ? $this->getPathLabel($entity, $label) : $label;
    }

    /**
     * The label of the term alone, shown to the users.
     */
    public function getLabel(AttributeEntity $entity): string
    {
        return $this->translate($entity->getValue(), $entity->getTranslations());
    }

    /**
     * The entity designated by a term, ignoring the case and the spaces: by its offered label, else by its value, a
     * translation or a synonym (an approved entity first, a pending one otherwise; in a hierarchy, a single entity
     * bearing this name), else by the last segment of a path when a single entity bears this name.
     */
    public function match(string $term): ?AttributeEntity
    {
        $term = self::normalize($term);
        if ('' === $term) {
            return null;
        }

        $offered = $this->getOffered()[$this->normalizeLabel($term)] ?? null;
        if (null !== $offered) {
            return $offered['entity'];
        }

        // In a hierarchy, a name without its path may designate terms of several branches
        $entities = $this->findByName($term);
        if ([] !== $entities && (!$this->isHierarchical() || 1 === count($entities))) {
            return $entities[0];
        }

        if ($this->isPath($term)) {
            $segments = explode('>', $term);
            $entities = $this->findByName(self::normalize(end($segments)));

            return 1 === count($entities) ? $entities[0] : null;
        }

        return null;
    }

    /**
     * Whether the term is written as a path of the hierarchy.
     */
    public function isPath(string $term): bool
    {
        return $this->isHierarchical() && str_contains($term, '>');
    }

    /**
     * Registers an entity created for a term, so that the same term answered twice matches it.
     */
    public function add(AttributeEntity $entity): void
    {
        if (AttributeEntity::STATUS_APPROVED === $entity->getStatus()) {
            $this->approved[] = $entity;
        } else {
            $this->pending[] = $entity;
        }
        $this->offered = null;
    }

    public static function normalize(string $term): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $term) ?? $term));
    }

    /**
     * @return array<string, array{label: string, entity: AttributeEntity}>
     */
    private function getOffered(): array
    {
        if (null !== $this->offered) {
            return $this->offered;
        }

        $labels = [];
        $counts = [];
        foreach ($this->approved as $i => $entity) {
            $label = $this->getLabel($entity);
            if ('' === $label) {
                continue;
            }
            $labels[$i] = $this->isHierarchical() ? $this->getPathLabel($entity, $label) : $label;
            $key = $this->normalizeLabel($labels[$i]);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $this->offered = [];
        foreach ($labels as $i => $label) {
            $entity = $this->approved[$i];
            if ($counts[$this->normalizeLabel($label)] > 1 && null !== $entity->getNote()) {
                $label = sprintf('%s (%s)', $label, $entity->getNote());
            }
            $this->offered[$this->normalizeLabel($label)] ??= ['label' => $label, 'entity' => $entity];
        }

        return $this->offered;
    }

    private function getPathLabel(AttributeEntity $entity, string $label): string
    {
        $segments = [];
        foreach ($entity->getPath() as $ancestor) {
            $segments[] = $this->translate($ancestor['value'], $ancestor['translations']);
        }
        $segments[] = $label;

        return implode(self::PATH_SEPARATOR, array_filter($segments, static fn (string $segment): bool => '' !== $segment));
    }

    /**
     * @param array<string, string>|null $translations
     */
    private function translate(?string $value, ?array $translations): string
    {
        $translations = array_filter($translations ?? [], static fn (string $t): bool => '' !== trim($t));
        $locale = [] !== $translations ? LocaleUtil::getBestLocale(array_keys($translations), [$this->language]) : null;

        return trim((string) ((null !== $locale ? $translations[$locale] ?? null : null) ?? $value));
    }

    private function normalizeLabel(string $label): string
    {
        return self::normalize($this->isHierarchical() ? str_replace('>', self::PATH_SEPARATOR, $label) : $label);
    }

    /**
     * @param string $name a normalized name
     *
     * @return list<AttributeEntity> the approved ones first
     */
    private function findByName(string $name): array
    {
        if ('' === $name) {
            return [];
        }

        $found = [];
        foreach ([...$this->approved, ...$this->pending] as $entity) {
            foreach (self::getNames($entity) as $entityName) {
                if (self::normalize($entityName) === $name) {
                    $found[] = $entity;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function getNames(AttributeEntity $entity): array
    {
        $names = [(string) $entity->getValue()];
        foreach ($entity->getTranslations() ?? [] as $translation) {
            $names[] = $translation;
        }
        foreach ($entity->getSynonyms() ?? [] as $synonyms) {
            foreach ($synonyms as $synonym) {
                $names[] = $synonym;
            }
        }

        return $names;
    }
}
