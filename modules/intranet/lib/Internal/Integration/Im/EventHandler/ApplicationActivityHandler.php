<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Im\EventHandler;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\InstallDesktopAppStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\InstallMobileAppStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\UserIsNotResponsibleException;
use Bitrix\Intranet\Internal\Service\ImplementationSection\StepCompletionService;
use Bitrix\Main\Event;
use Bitrix\Main\Type\DateTime;

class ApplicationActivityHandler
{
	private readonly StepCompletionService $service;

	public function __construct(?StepCompletionService $service = null)
	{
		$this->service = $service ?? new StepCompletionService();
	}

	public static function handleDesktop(Event $event): void
	{
		(new self())->process($event, 'DESKTOP_LAST_DATE', new InstallDesktopAppStep());
	}

	public static function handleMobile(Event $event): void
	{
		(new self())->process($event, 'MOBILE_LAST_DATE', new InstallMobileAppStep());
	}

	public function process(Event $event, string $activityDateField, Step $step): void
	{
		$userId = $this->getUserIdWithNewActivity($event, $activityDateField);

		if ($userId === null)
		{
			return;
		}

		try
		{
			$this->service->complete($step, $userId);
		}
		catch (UserIsNotResponsibleException)
		{
		}
	}

	private function getUserIdWithNewActivity(Event $event, string $activityDateField): ?int
	{
		$userId = (int)$event->getParameter('USER_ID');
		$current = $event->getParameter($activityDateField);
		$previous = $event->getParameter('PREVIOUS_VALUES')[$activityDateField] ?? null;

		if ($userId <= 0 || !$current instanceof DateTime)
		{
			return null;
		}

		if ($previous instanceof DateTime && $previous->getTimestamp() >= $current->getTimestamp())
		{
			return null;
		}

		return $userId;
	}
}
