<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * The verdict of one answer (ALG-01): either the task is over and the slot of the winning button is
 * known, or the node keeps waiting. A finished outcome always carries a slot, an unfinished one never
 * does, so the caller has no third case to handle.
 */
final readonly class CompletionOutcome
{
	private function __construct(
		public bool $isFinished,
		public ?int $slot,
	) {}

	public static function finish(int $slot): self
	{
		return new self(true, $slot);
	}

	public static function waitMore(): self
	{
		return new self(false, null);
	}
}
