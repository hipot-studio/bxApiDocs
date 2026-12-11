<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\Scrum;

use Bitrix\Tasks\V2\Internal\Entity\ScrumPlacement;
use Bitrix\Tasks\V2\Internal\Service\Scrum\TaskPlacementService;
use Bitrix\Tasks\V2\Public\Provider\Params\Scrum\ScrumPlacementParams;

/**
 * The public door to the placement of a task in scrum, for the controllers of the module and for
 * other modules. Inside tasks the answer is asked of TaskPlacementService directly: a provider
 * calling another provider is the coupling the architecture of the module warns against, and the
 * layers below Public must not depend on Public at all.
 *
 * The provider carries no logic of its own: it unwraps the params into the scalars the service
 * takes and hands the answer back. No right is checked here; the caller checks the right to read
 * the task, as it does for the moving side of the same service.
 */
class ScrumPlacementProvider
{
	public function __construct(
		private readonly TaskPlacementService $taskPlacementService,
	)
	{
	}

	/**
	 * Returns where the task stands in scrum, or null when the question does not apply: the project
	 * of the task is not a scrum one, or there is no such task. ScrumPlacement::None means the
	 * opposite — the task is in a scrum project and stands nowhere in it.
	 *
	 * The params carry a list because the input of this question is expected to grow; today the
	 * only caller asks about one task, so the first of them is answered and the rest ignored.
	 */
	public function get(ScrumPlacementParams $params): ?ScrumPlacement
	{
		$taskId = (int)($params->taskIds[0] ?? 0);

		return $this->taskPlacementService->getPlacement($taskId);
	}
}
