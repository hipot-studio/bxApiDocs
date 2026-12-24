<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config\Dto;

use Bitrix\AiAssistant\Config\Enum\TooltipGateLevel;

/**
 * Decision of the tooltip gate resolver: the outcome plus the reason a caller reports to analytics.
 *
 * Construction goes through allow()/deny() only, so a denial always carries both the level
 * and its block reason, and an allowance carries neither.
 */
final class TooltipGateDecisionDto
{
	private function __construct(
		public readonly bool $allowed,
		public readonly ?TooltipGateLevel $level,
		public readonly ?string $reason,
	)
	{
	}

	public static function allow(): self
	{
		return new self(true, null, null);
	}

	public static function deny(TooltipGateLevel $level): self
	{
		return new self(false, $level, $level->getBlockReason());
	}
}
