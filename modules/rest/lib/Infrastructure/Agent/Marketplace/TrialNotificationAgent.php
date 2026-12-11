<?php

declare(strict_types=1);

namespace Bitrix\Rest\Infrastructure\Agent\Marketplace;

use Bitrix\Rest\Public\Command\Marketplace\SendTrialNotificationCommand;

final class TrialNotificationAgent
{
	public static function sendReminder(): string
	{
		(new SendTrialNotificationCommand(SendTrialNotificationCommand::REMINDER))->run();

		return '';
	}
}
