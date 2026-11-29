<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Attribute;

/**
 * The action refuses to run as an item of a batch call.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class NoBatch
{
}
