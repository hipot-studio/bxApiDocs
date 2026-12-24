<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter;

use Bitrix\Main\Context;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\HttpResponse;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Internal\Integration\Intranet\UserChecker;

final class IntranetUserFilter extends Base
{
	public const ERROR_CODE = 'allowed_only_intranet_user';

	public function __construct(private readonly bool $allowExtranet = false)
	{
		parent::__construct();
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		$userId = (int)$this->getAction()->getCurrentUser()?->getId();
		$userChecker = $this->getUserChecker();
		if ($userChecker->isIntranet($userId) || ($this->allowExtranet && $userChecker->isExtranetGroupMember($userId)))
		{
			return null;
		}

		$this->addError(new Error('Access denied.', self::ERROR_CODE));
		$response = Context::getCurrent()->getResponse();
		if ($userId > 0 && $response instanceof HttpResponse)
		{
			$response->setStatus(403);
		}

		return new EventResult(EventResult::ERROR, null, null, $this);
	}

	private function getUserChecker(): UserChecker
	{
		/** @var UserChecker $userChecker */
		$userChecker = Container::getInstance()->get(UserChecker::class);

		return $userChecker;
	}
}
