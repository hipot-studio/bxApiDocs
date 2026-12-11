<?php

namespace Bitrix\Crm\Controller\Timeline\Trait;

use Bitrix\Crm\Activity\BindIdentifier;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Controller\Validator;
use Bitrix\Crm\Controller\Validator\Validation;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;

trait ActivityLoader
{
	protected function loadActivity(int $activityId, int $ownerTypeId, int $ownerId): ?array
	{
		$itemIdentifier = ItemIdentifier::createByParams($ownerTypeId, $ownerId);
		if ($itemIdentifier === null)
		{
			$this->addError(ErrorCode::getOwnerNotFoundError());

			return null;
		}

		$binding = new BindIdentifier($itemIdentifier, $activityId);

		$validation = (new Validation())
			->validate($binding->getActivityId(), [new Validator\Activity\ActivityExists()])
		;
		if ($this->isBindingToldToReader($itemIdentifier))
		{
			$validation->validate($binding, [new Validator\Activity\BindingExists()]);
		}
		$validation->validate($itemIdentifier, [new Validator\Activity\ReadPermission()]);

		if (!$validation->isSuccess())
		{
			$this->addErrors($validation->getErrors());

			return null;
		}

		return Container::getInstance()->getActivityBroker()->getById($activityId);
	}

	/**
	 * Whether what the activity says is closed to the user of the hit: a letter or a call of a record whose client
	 * is closed to him ({@see FormActivityConcealment::closedContentIdsAmong()}). An action over its content - its
	 * record, its transcript, its summary, its scoring - answers it as an activity that is not there; an action
	 * over the activity itself (to complete it, to move its deadline) goes on.
	 *
	 * @param array<string, mixed> $activity the row with its `ID`, `TYPE_ID` and `PROVIDER_ID`
	 */
	protected function isContentClosedToReader(array $activity): bool
	{
		return FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId())
			->closedContentIdsAmong([$activity]) !== []
		;
	}

	/**
	 * Whether a record is bound to an activity is told to the one who may read the record. To a reader a client may
	 * be closed to, a record he may not read is refused the same way bound or not: the two answers apart would
	 * name the hidden client of the record the activity is of.
	 */
	private function isBindingToldToReader(ItemIdentifier $owner): bool
	{
		$readerId = (int)Container::getInstance()->getContext()->getUserId();
		if (!FormActivityConcealment::forHitReader($readerId)->mayClose())
		{
			return true;
		}

		return (new Validator\Activity\ReadPermission())->validate($owner)->isSuccess();
	}
}
