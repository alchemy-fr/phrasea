<?php

declare(strict_types=1);

namespace App\Api\Serializer;

/**
 * An output DTO whose embedded normalization is reused for the rest of the response.
 *
 * The same object is normalized once per response, however often and wherever the
 * response embeds it: its output mapper must only depend on the mapped object and the
 * current user, and no property leading to it may change the serialization context
 * (#[Context] groups, attributes...).
 */
interface CacheableEmbeddedOutputInterface
{
}
