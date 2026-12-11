<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

use Bitrix\Crm\V2\Internal\Access\Activity\Operation;
use Bitrix\Main\Result;

/**
 * Deletes an activity, or moves it to the recycle bin where the settings of the module say so.
 *
 * The right checked is the right to delete over the bound objects; the restriction over the records of calls is not
 * checked here, the pipeline of a delete refuses with {@see ActivityCommandError::ACCESS_DENIED} on its own.
 */
final class DeleteActivityCommand extends AbstractActivityCommand
{
	/**
	 * @param int|null $contextEntityTypeId the type the activity is deleted in; an activity bound to no object of
	 *        it is not found. Null deletes regardless of the types it is bound to.
	 */
	public function __construct(
		private readonly int $activityId,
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
			!$access->can($this->getUserId(), $this->activityId, Operation::Delete)
			|| !$this->isBoundToType($this->activityId, $this->contextEntityTypeId)
		)
		{
			return self::refusal(ActivityCommandError::NOT_FOUND);
		}

		return self::answerOf($this->lifecycleService()->delete($this->activityId, $this->operationContext()));
	}
}
