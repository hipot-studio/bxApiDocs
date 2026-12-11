<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Scrum;

use Bitrix\Tasks\V2\Internal\Entity\ScrumPlacement;

/**
 * The answer of TaskPlacementService about a set of tasks: a placement, or the absence of one, per
 * task asked about. Absence means the question does not apply to that task, which is why a plain
 * list of placements cannot carry this answer and a map keyed by task is needed.
 *
 * It is a helper of that service and of nothing else, so it lives next to it rather than among the
 * entities: no response and no caller outside the service hands it around.
 */
final class ScrumPlacementMap
{
	/**
	 * @param array<int, ScrumPlacement|null> $placements
	 */
	public function __construct(
		private readonly array $placements = [],
	)
	{
	}

	/**
	 * A task the map was not asked about and a task the question does not apply to answer the same
	 * way, because to a caller holding the answer both mean there is no placement to show.
	 */
	public function get(int $taskId): ?ScrumPlacement
	{
		return $this->placements[$taskId] ?? null;
	}

	/**
	 * @return array<int, ScrumPlacement|null>
	 */
	public function toArray(): array
	{
		return $this->placements;
	}
}
