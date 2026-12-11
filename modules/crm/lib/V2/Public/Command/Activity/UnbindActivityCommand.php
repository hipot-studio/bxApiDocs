<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

use Bitrix\Crm\V2\Internal\Access\Activity\Operation;
use Bitrix\Crm\V2\Internal\Service\Activity\Binding\BindingSetPlanner;
use Bitrix\Main\Result;

/**
 * Unbinds an activity from a CRM object.
 *
 * The other bindings keep their rows. An object the activity is not bound to changes nothing and succeeds, once the
 * user may change it; the last binding is not removed, the pipeline refuses with
 * {@see ActivityCommandError::WITHOUT_BINDINGS}.
 */
final class UnbindActivityCommand extends AbstractActivityCommand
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
		$planned = (new BindingSetPlanner())->unbind($current, self::bindingOf($this->entityTypeId, $this->entityId));

		return $this->storeBindings($this->activityId, $current, $planned);
	}
}
