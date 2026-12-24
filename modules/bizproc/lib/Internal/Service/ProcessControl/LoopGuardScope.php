<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

/**
 * The origin of the chain of the run being executed now: each run puts its own frame for its turn, a run outside
 * any chain an empty one. The nearest executed run decides, so a run created during the turn of a handler is
 * marked however indirectly it was started, while a run created before or after that turn, or by another run
 * resumed from it, is not.
 */
final class LoopGuardScope
{
	/** @var list<?string> */
	private static array $frames = [];

	public static function run(?string $originWorkflowId, \Closure $code): mixed
	{
		self::$frames[] = $originWorkflowId === '' ? null : $originWorkflowId;

		try
		{
			return $code();
		}
		finally
		{
			array_pop(self::$frames);
		}
	}

	/**
	 * Whether a run takes its turn now, one outside any chain included.
	 */
	public static function isActive(): bool
	{
		return self::$frames !== [];
	}

	public static function getCurrentOrigin(): ?string
	{
		return self::$frames === [] ? null : self::$frames[array_key_last(self::$frames)];
	}
}
