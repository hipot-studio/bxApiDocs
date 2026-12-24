<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\ActionFilter;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Event;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;

class IntranetCaller extends Base
{
	public function __construct(private readonly string $refusalReason = RestAccessDeniedException::EXTERNAL)
	{
		parent::__construct();
	}

	/**
	 * @throws RestAccessDeniedException
	 */
	public function onBeforeAction(Event $event): null
	{
		if (!$this->isIntranetUser((int)CurrentUser::get()->getId()))
		{
			throw new RestAccessDeniedException($this->refusalReason);
		}

		return null;
	}

	protected function isIntranetUser(int $userId): bool
	{
		return UserService::isIntranetUser($userId);
	}
}
