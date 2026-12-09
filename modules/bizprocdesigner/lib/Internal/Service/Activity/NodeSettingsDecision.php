<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

/**
 * Verdict of NodeSettingsAccess. Neither refused nor granted means the template is not a Nodes one and the
 * caller runs its existing code.
 */
final readonly class NodeSettingsDecision
{
	private function __construct(
		public bool $refused,
		public ?NodeSettingsGrant $grant,
	)
	{
	}

	public static function notNodes(): self
	{
		return new self(false, null);
	}

	public static function refused(): self
	{
		return new self(true, null);
	}

	public static function granted(NodeSettingsGrant $grant): self
	{
		return new self(false, $grant);
	}
}
