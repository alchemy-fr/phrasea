<?php

declare(strict_types=1);

namespace App\Attribute\Version;

use DiffMatchPatch\Diff;
use DiffMatchPatch\DiffMatchPatch;

/**
 * The text patches of the attribute versions (diff-match-patch format).
 *
 * Applying a patch is fuzzy: it may succeed on a text close to the expected one. Only the
 * hashes stored with the patch guarantee that the result is the exact text (see
 * AttributeHistoryReplayer).
 */
final class AttributeTextPatcher
{
    final public const string HUNK_EQUAL = 'equal';
    final public const string HUNK_REMOVED = 'removed';
    final public const string HUNK_ADDED = 'added';

    /**
     * Shown between two patches of a same text, instead of the unchanged text they skip.
     */
    final public const string GAP = '…';

    public static function hash(string $text): string
    {
        return hash('xxh128', $text);
    }

    /**
     * The patch turning $from into $to.
     */
    public function make(string $from, string $to): string
    {
        $dmp = new DiffMatchPatch();

        return $dmp->patch_toText($dmp->patch_make($from, $to));
    }

    /**
     * The patch turning $from into $to, when applying it to $from gives $to exactly: the
     * diff-match-patch port does not keep the characters outside of the Basic Multilingual Plane
     * (emoji...) in the text form of a patch.
     */
    public function makeExact(string $from, string $to): ?string
    {
        $patch = $this->make($from, $to);

        return $this->apply($patch, $from) === $to ? $patch : null;
    }

    /**
     * @return string|null the patched text, null when a part of the patch does not apply
     */
    public function apply(string $patch, string $from): ?string
    {
        $dmp = new DiffMatchPatch();
        try {
            $patches = $dmp->patch_fromText($patch);
        } catch (\InvalidArgumentException|\UnexpectedValueException) {
            return null;
        }

        [$text, $results] = $dmp->patch_apply($patches, $from);
        foreach ($results as $applied) {
            if (true !== $applied) {
                return null;
            }
        }

        return $text;
    }

    /**
     * The parts of a stored patch, from the point of view of the change it undoes: the patch goes
     * from the new text back to the old one, so what it removes was added by the change, and
     * what it inserts was removed by it.
     *
     * @return list<array{op: string, text: string}>
     */
    public function toHunks(string $patch): array
    {
        $dmp = new DiffMatchPatch();
        try {
            $patches = $dmp->patch_fromText($patch);
        } catch (\InvalidArgumentException|\UnexpectedValueException) {
            return [];
        }

        $hunks = [];
        foreach ($patches as $i => $p) {
            if ($i > 0) {
                $hunks[] = ['op' => self::HUNK_EQUAL, 'text' => self::GAP];
            }
            $first = count($hunks);
            foreach ($p->getChanges() as [$op, $text]) {
                $op = match ($op) {
                    Diff::DELETE => self::HUNK_ADDED,
                    Diff::INSERT => self::HUNK_REMOVED,
                    default => self::HUNK_EQUAL,
                };
                $last = array_key_last($hunks);
                if (null !== $last && $last >= $first && $hunks[$last]['op'] === $op) {
                    $hunks[$last]['text'] .= $text;
                } elseif (self::HUNK_REMOVED === $op && null !== $last && $last >= $first && self::HUNK_ADDED === $hunks[$last]['op']) {
                    // What was removed reads before what replaced it
                    array_splice($hunks, $last, 0, [['op' => $op, 'text' => $text]]);
                } else {
                    $hunks[] = ['op' => $op, 'text' => $text];
                }
            }
        }

        return $hunks;
    }
}
