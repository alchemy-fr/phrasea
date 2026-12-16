<?php

declare(strict_types=1);

namespace App\Api\Serializer;

/**
 * An output DTO embedded many times in a response (the attributes of the assets of a
 * page...) and made of plain values: scalars, dates, arrays of them, and relations
 * whose output is a CacheableEmbeddedOutputInterface.
 *
 * FlatOutputNormalizer replays on such a DTO what the API Platform normalizer did on
 * the previous ones of the response instead of running it again.
 */
interface FlatOutputInterface
{
}
