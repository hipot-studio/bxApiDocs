<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Marketplace;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;

class TrialNotificationService
{
	public const REMINDER_NAME
		= 'Bitrix\\Rest\\Infrastructure\\Agent\\Marketplace\\TrialNotificationAgent::sendReminder();'
	;
	public const STATUS_OPTION = 'market_trial_notification_status';

	public function onStatusChanged(string $status): void
	{
		if (in_array($status, ['N', 'Y'], true))
		{
			$this->setOption(self::STATUS_OPTION, $status);
			$this->removeAgent(self::REMINDER_NAME, 'rest');
		}
	}

	public function wasActivationSent(): bool
	{
		return $this->getOption(self::STATUS_OPTION) === 'T';
	}

	public function markActivationSent(): void
	{
		$this->setOption(self::STATUS_OPTION, 'T');
	}

	public function scheduleReminder(int $finalDateTimestamp): void
	{
		$reminder = DateTime::createFromTimestamp($finalDateTimestamp);
		$reminder->setTimeZone(new \DateTimeZone($this->getPortalTimeZone()));
		$reminder->setTime(0, 0);
		$reminder->add('-P2D');
		$reminder->setDefaultTimeZone();
		$reminder->disableUserTime();
		$this->addReminderAgent($reminder);
	}

	protected function addReminderAgent(DateTime $reminder): void
	{
		\CAgent::AddAgent(self::REMINDER_NAME, 'rest', 'N', 60, '', 'Y', $reminder->toString());
	}

	protected function removeAgent(string $name, string $module): void
	{
		\CAgent::RemoveAgent($name, $module);
	}

	protected function getPortalTimeZone(): string
	{
		$timeZone = trim((string)Option::get('main', 'default_time_zone', ''));
		try
		{
			new \DateTimeZone($timeZone);

			return $timeZone;
		}
		catch (\Exception)
		{
			return date_default_timezone_get();
		}
	}

	protected function getOption(string $name): string
	{
		return (string)Option::get('rest', $name, '');
	}

	protected function setOption(string $name, string $value): void
	{
		Option::set('rest', $name, $value);
	}
}
