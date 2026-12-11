<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

use Bitrix\Crm\V2\Internal\Access\Activity\Operation;
use Bitrix\Crm\V2\Internal\Service\Activity\Binding\BindingSetPlanner;
use Bitrix\Main\Result;

/**
 * Moves a binding of an activity from one CRM object to another, as one write.
 *
 * Every refusal comes before anything is written, so the set is either replaced or left as it was. The rights are
 * checked on the object the binding leaves first, then on the one it goes to, and only then is the binding looked
 * for: a binding the activity does not have is {@see ActivityCommandError::BINDING_NOT_FOUND}. Moving to an object
 * the activity is already bound to leaves its row as it was.
 */
final class MoveActivityBindingCommand extends AbstractActivityCommand
{
	public function __construct(
		private readonly int $activityId,
		private readonly int $fromTypeId,
		private readonly int $fromId,
		private readonly int $toTypeId,
		private readonly int $toId,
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

		if (
			!$this->canChangeParent($access, $this->fromTypeId, $this->fromId)
			|| !$this->canChangeParent($access, $this->toTypeId, $this->toId)
		)
		{
			return self::refusal(ActivityCommandError::PARENT_ACCESS_DENIED);
		}

		$current = $access->getBindings($this->activityId);
		$planned = (new BindingSetPlanner())->move(
			$current,
			self::bindingOf($this->fromTypeId, $this->fromId),
			self::bindingOf($this->toTypeId, $this->toId),
		);
		if ($planned === null)
		{
			return self::refusal(ActivityCommandError::BINDING_NOT_FOUND);
		}

		return $this->storeBindings($this->activityId, $current, $planned);
	}
}
