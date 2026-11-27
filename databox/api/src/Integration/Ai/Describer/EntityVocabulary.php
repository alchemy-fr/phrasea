<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\LocaleUtil;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;

/**
 * The terms of an entity list offered to the model, and the matching of the terms it answers.
 */
final class EntityVocabulary
{
    /**
     * A larger list would flood the prompt: its attribute is not described.
     */
    final public const int MAX_TERMS = 500;

    /**
     * @param AttributeEntity[] $approved the terms offered to the model
     * @param AttributeEntity[] $pending  the terms waiting for an approval, matched but not offered
     */
    public function __construct(
        private readonly EntityList $list,
        private readonly string $language,
        private array $approved,
        private array $pending,
        private readonly bool $allowNew,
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

    public function isOverflowing(): bool
    {
        return count($this->approved) > self::MAX_TERMS;
    }

    /**
     * @return string[] the labels of the approved terms, in the language of the target
     */
    public function getTerms(): array
    {
        $terms = [];
        foreach ($this->approved as $entity) {
            $label = $this->getLabel($entity);
            if ('' !== $label) {
                $terms[self::normalize($label)] ??= $label;
            }
        }

        return array_values($terms);
    }

    public function getLabel(AttributeEntity $entity): string
    {
        $translations = array_filter($entity->getTranslations() ?? [], static fn (mixed $t): bool => is_string($t) && '' !== trim($t));
        $locale = [] !== $translations ? LocaleUtil::getBestLocale(array_keys($translations), [$this->language]) : null;

        return trim((string) ((null !== $locale ? $translations[$locale] ?? null : null) ?? $entity->getValue()));
    }

    /**
     * The entity whose value, translation or synonym is the term, ignoring the case and the
     * spaces: an approved one first, a pending one otherwise.
     */
    public function match(string $term): ?AttributeEntity
    {
        $term = self::normalize($term);
        if ('' === $term) {
            return null;
        }

        foreach ([$this->approved, $this->pending] as $entities) {
            foreach ($entities as $entity) {
                foreach (self::getNames($entity) as $name) {
                    if (self::normalize($name) === $term) {
                        return $entity;
                    }
                }
            }
        }

        return null;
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
    }

    public static function normalize(string $term): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $term) ?? $term));
    }

    /**
     * @return string[]
     */
    private static function getNames(AttributeEntity $entity): array
    {
        $names = [(string) $entity->getValue()];
        foreach ($entity->getTranslations() ?? [] as $translation) {
            if (is_string($translation)) {
                $names[] = $translation;
            }
        }
        foreach ($entity->getSynonyms() ?? [] as $synonyms) {
            foreach (is_array($synonyms) ? $synonyms : [] as $synonym) {
                if (is_string($synonym)) {
                    $names[] = $synonym;
                }
            }
        }

        return $names;
    }
}
