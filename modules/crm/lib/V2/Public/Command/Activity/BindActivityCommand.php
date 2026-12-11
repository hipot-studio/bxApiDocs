<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

use Bitrix\Crm\V2\Internal\Access\Activity\Operation;
use Bitrix\Crm\V2\Internal\Service\Activity\Binding\BindingSetPlanner;
use Bitrix\Main\Result;

/**
 * Binds an activity to one more CRM object.
 *
 * The new binding goes last and the bindings the activity has keep their rows; a binding the activity already has
 * changes nothing and succeeds. Over the limit of bindings the storage keeps the objects with the largest ids.
 */
final class BindActivityCommand extends AbstractActivityCommand
{
	public function __construct(
		private readonly int $activityId,
		private readonly int $entityTypeId,
		private readonly int $entityId,
		int $userId,
	)
	{
		parent::__construct($userId);
	}

	protected function execute(): Result
	{
		$access = $this->accessTo($this->activityId);
		if (!$access->can($this->getUserId(), $this->activityId, Operation::Update))
		{
			return self::refusal(ActivityCommandError::NOT_FOUND);
		}

		if (!$this->canChangeParent($access, $this->entityTypeId, $this->entityId))
		{
			return self::refusal(ActivityCommandError::PARENT_ACCESS_DENIED);
		}

		$current = $access->getBindings($this->activityId);
		$planned = (new BindingSetPlanner())->bind($current, self::bindingOf($this->entityTypeId, $this->entityId));

		return $this->storeBindings($this->activityId, $current, $planned);
	}
}
