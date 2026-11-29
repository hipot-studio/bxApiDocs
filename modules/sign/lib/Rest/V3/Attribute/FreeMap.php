<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Attribute;

/**
 * A request property holding a map whose keys and values the request class checks itself.
 *
 * Without it an array property of a sign REST v3 request must declare its nested shape.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class FreeMap
{
}
