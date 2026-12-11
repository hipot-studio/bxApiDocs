<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Selection;

/**
 * "Type, grid, filter" frozen at the moment a run is queued and never recomputed afterwards:
 * `Factory::getFilterValue()` without an explicit value reads the filter the user has right now,
 * which by the time the agent runs is no longer the filter the run was started with.
 */
final class SelectionSnapshot
{
	public function __construct(
		public readonly int $entityTypeId,
		public readonly string $gridId,
		public readonly array $filter,
	)
	{
	}
}

