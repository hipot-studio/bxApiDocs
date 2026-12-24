<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\RemoteMcp\Enum\LockReason;

/**
 * Lock of remote MCP together with the way out of it. The answer belongs to the portal, not to a
 * row, so a list resolves it once and hands it down instead of asking the domain per item.
 *
 * The regional flag is not a field of the wire format: it only lets the refusal word itself
 * without naming a reason that does not apply in such a region.
 */
final class McpLockDto
{
	public function __construct(
		public readonly LockReason $reason,
		public readonly ?string $sliderCode,
		public readonly ?string $sliderFeatureId,
		public readonly bool $isFeatureMissingInRegion = false,
	)
	{
	}
}
