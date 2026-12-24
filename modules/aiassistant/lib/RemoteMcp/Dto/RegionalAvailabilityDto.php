<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

/**
 * Answer of the regional policy in one piece, so a caller that needs more than one of its parts
 * runs the chain once instead of per part. Built on every ask: it is a value, not a cache.
 */
final class RegionalAvailabilityDto
{
	public function __construct(
		public readonly ?bool $availability,
		public readonly bool $isFeatureMissingInRegion,
	)
	{
	}

	public function isVibePlusTariffRefusal(): bool
	{
		return $this->availability === false && !$this->isFeatureMissingInRegion;
	}
}
