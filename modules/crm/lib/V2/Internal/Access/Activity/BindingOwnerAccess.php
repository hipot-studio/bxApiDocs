<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Access\Activity;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;
use CCrmOwnerType;
use Closure;

/**
 * Whether a user may bind an activity to a CRM object or unbind it from one: the object exists, and the user may
 * update it.
 *
 * The existence is checked because the right alone does not answer it: an administrator may update an object of any
 * id, an absent one included. An absent object and a forbidden one are one answer.
 */
final class BindingOwnerAccess
{
	private readonly ActivityAccess $access;

	private readonly Closure $ownerExists;

	/**
	 * @param Closure|null $ownerExists `function (ActivityBinding $owner): bool`; null looks the object up without
	 *        checking any right.
	 */
	public function __construct(?ActivityAccess $access = null, ?Closure $ownerExists = null)
	{
		$this->access = $access ?? Container::getInstance()->getActivityAccess();
		$this->ownerExists = $ownerExists ?? static function (ActivityBinding $owner): bool {
			$info = null;

			return CCrmOwnerType::TryGetEntityInfo(
				$owner->getOwnerType()->getId(),
				$owner->getOwnerId(),
				$info,
				false,
			);
		};
	}

	public function canChange(int $userId, ActivityBinding $owner): bool
	{
		if ($userId <= 0 || !($this->ownerExists)($owner))
		{
			return false;
		}

		return $this->access->canAddToOwner($userId, $owner);
	}
}
