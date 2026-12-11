<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\Params\Scrum;

/**
 * The input of the placement provider. It carries the tasks asked about and nothing else: the
 * project of a task is derived from the task itself and never handed over by the caller, so that
 * nobody can ask where a task stands relative to a project it does not belong to.
 *
 * An object rather than a bare identifier because the input of this question has already changed
 * once: a field added here leaves the public contract and its callers alone.
 */
final class ScrumPlacementParams
{
	/**
	 * @param int[] $taskIds
	 */
	public function __construct(
		public readonly array $taskIds = [],
	)
	{
	}

	public static function mapFromId(int $taskId): static
	{
		return new static([$taskId]);
	}
}
