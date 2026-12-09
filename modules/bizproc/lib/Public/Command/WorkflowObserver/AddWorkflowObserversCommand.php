<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowObserver;

use Bitrix\Main\Command\AbstractCommand;

/**
 * Makes the users of the codes observers of the process; the users already observing are kept as they are.
 * An inactive user given by a group code only is dropped silently, an inactive or missing one given by an explicit
 * code fails the request.
 *
 * The codes are `user_<id>`, the groups of \CBPHelper (`group_u<id>`, `group_g<id>`, `group_d<id>`, `group_sg<id>`
 * and others) and the roles of the document type of the process. Two modes: `asSystem = false` checks the right of
 * `userId` to edit the observers, `asSystem = true` checks no right and writes the new rows with no author
 * (`ADDED_BY = 0`). The errors, the order of the checks and the limit of a request come in the result, not as an
 * exception: see the section «Наблюдатели процесса: внутренний API» of
 * bizproc/.ai/knowledge-base/architecture/workflow-core/architecture.md and the codes of
 * {@see WorkflowObserversResult}.
 *
 * @method WorkflowObserversResult run()
 */
final class AddWorkflowObserversCommand extends AbstractCommand
{
	/**
	 * @param list<mixed> $codes
	 * @param int $userId the acting user, the author of the new rows out of the system mode
	 * @param bool $asSystem the right is not checked and the new rows have no author
	 */
	public function __construct(
		public readonly string $workflowId,
		public readonly array $codes,
		public readonly int $userId,
		public readonly bool $asSystem,
	)
	{
	}

	protected function execute(): WorkflowObserversResult
	{
		return (new AddWorkflowObserversCommandHandler())($this);
	}
}
