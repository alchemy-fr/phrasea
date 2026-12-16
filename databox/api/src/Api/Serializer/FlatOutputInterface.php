<?php

declare(strict_types=1);

namespace App\Api\Serializer;

/**
 * An output DTO embedded many times in a response (the attributes, the files, the
 * collections of the assets of a page...) and mostly made of plain values: scalars,
 * dates, enums, arrays of them, and relations whose output is a
 * CacheableEmbeddedOutputInterface.
 *
 * FlatOutputNormalizer replays on such a DTO what the API Platform normalizer did on
 * the previous ones of the response instead of running it again. A DTO holding
 * anything else in the serialized properties still goes through the API Platform
 * normalizer: the interface is worth it when that is the exception.
 */
interface FlatOutputInterface
{
}
