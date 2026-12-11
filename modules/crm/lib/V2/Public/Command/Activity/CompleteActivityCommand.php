<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

use Bitrix\Crm\V2\Internal\Access\Activity\Operation;
use Bitrix\Main\Result;

/**
 * Completes an activity, or takes it back into work.
 *
 * The status is never named here: the pipeline derives it from the previous state, so an activity completed by
 * automation stays so when it is completed again, and one taken back into work is waiting. A repeat in the state the
 * activity is already in changes nothing and succeeds.
 */
final class CompleteActivityCommand extends AbstractActivityCommand
{
	/**
	 * @param int|null $contextEntityTypeId the type the activity is completed in; an activity bound to no object of
	 *        it is not found. Null completes regardless of the types it is bound to.
	 */
	public function __construct(
		private readonly int $activityId,
		private readonly bool $isCompleted,
		int $userId,
		private readonly ?int $contextEntityTypeId = null,
	)
	{
		parent::__construct($userId);
	}

	protected function execute(): Result
	{
		$access = $this->accessTo($this->activityId);
		if (
			!$access->can($this->getUserId(), $this->activityId, Operation::Complete)
			|| !$this->isBoundToType($this->activityId, $this->contextEntityTypeId)
		)
		{
			return self::refusal(ActivityCommandError::NOT_FOUND);
		}

		return self::answerOf(
			$this->lifecycleService()->complete($this->activityId, $this->isCompleted, $this->operationContext()),
		);
	}
}
