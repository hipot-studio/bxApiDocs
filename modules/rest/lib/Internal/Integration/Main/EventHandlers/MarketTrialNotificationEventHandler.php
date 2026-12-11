<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Main\EventHandlers;

use Bitrix\Main\Event;
use Bitrix\Rest\Internal\Service\Marketplace\TrialNotificationService;
use Bitrix\Rest\Public\Command\Marketplace\SendTrialNotificationCommand;

class MarketTrialNotificationEventHandler
{
	public function __construct(
		private readonly TrialNotificationService $notificationService = new TrialNotificationService(),
	)
	{
	}

	public static function onSubscriptionStatusChanged(Event $event, ?self $handler = null): void
	{
		$handler ??= new self();
		$status = (string)$event->getParameter('value');
		$handler->notificationService->onStatusChanged($status);
		if ($status === 'T')
		{
			$handler->sendActivationNotification();
		}
	}

	public static function onSubscriptionActivationCompleted(Event $event, ?self $handler = null): void
	{
		// Complete activation when the initial expiration date is saved after the trial status.
		($handler ?? new self())->sendActivationNotification();
	}

	protected function sendActivationNotification(): void
	{
		(new SendTrialNotificationCommand(SendTrialNotificationCommand::ACTIVATION))->run();
	}
}
