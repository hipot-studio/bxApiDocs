<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\EventHandler\ImplementationSection;

use Bitrix\Intranet\Integration\HumanResources\HrUserService;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\InviteUsersStep;
use Bitrix\Intranet\Internal\Service\ImplementationSection\StepCompletionService;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;

class UsersInvitedHandler
{
	public function __construct(private readonly HrUserService $hrUserService = new HrUserService())
	{
	}

	public static function handle(Event $event): void
	{
		(new self())->process($event);
	}

	public function process(Event $event): void
	{
		if (!$this->hasInvitedIntranetUsers($event))
		{
			return;
		}

		(new StepCompletionService())->complete(new InviteUsersStep());

		EventManager::getInstance()->unRegisterEventHandler(
			'intranet',
			'onUserInvited',
			'intranet',
			self::class,
			'handle',
		);
	}

	private function hasInvitedIntranetUsers(Event $event): bool
	{
		return $this->hrUserService->filterEmployeesByUserIds((array)$event->getParameter('userId')) !== [];
	}
}
