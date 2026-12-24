<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\UsageMark;

use Bitrix\Main\Application;
use Bitrix\Main\ModuleManager;
use Bitrix\Rest\APAuth;
use Bitrix\Rest\Internal\Entity\UsageDirection;
use Bitrix\Rest\Internal\Integration\Main\Analytics\UsageMarkWriter;
use Bitrix\Rest\OAuth;

class UsageMarker
{
	private const COUNTED_AUTH_TYPES = [
		OAuth\Auth::AUTH_TYPE,
		APAuth\Auth::AUTH_TYPE,
	];

	public function __construct(
		private readonly DailyMarkSlots $slots = new DailyMarkSlots(),
		private readonly UsageMarkWriter $writer = new UsageMarkWriter(),
	)
	{
	}

	/**
	 * Schedules an incoming mark after the response for a successful webhook or application call on a cloud portal.
	 */
	public function markIncomingCall(?string $authType, bool $isSuccess): void
	{
		try
		{
			if (!$this->isCounted($authType, $isSuccess))
			{
				return;
			}

			if (!$this->slots->hasFreeSlot(UsageDirection::Incoming, $this->getToday()))
			{
				return;
			}

			Application::getInstance()->addBackgroundJob(
				[$this, 'record'],
				[UsageDirection::Incoming],
				Application::JOB_PRIORITY_LOW,
			);
		}
		catch (\Throwable $exception)
		{
			$this->writeToLog($exception);
		}
	}

	/**
	 * Records an outgoing mark at once. It is called from the sending of events: in the background job of the hit
	 * or synchronously in the CLI worker of the imconnector message queue (EventSender::sendQueued()).
	 */
	public function markOutgoingEvent(): void
	{
		try
		{
			if (!$this->isCloud())
			{
				return;
			}

			if ($this->slots->hasFreeSlot(UsageDirection::Outgoing, $this->getToday()))
			{
				$this->record(UsageDirection::Outgoing);
			}
		}
		catch (\Throwable $exception)
		{
			$this->writeToLog($exception);
		}
	}

	/**
	 * Takes the day at the moment of writing: the background job of the hit may run after midnight.
	 */
	public function record(UsageDirection $direction): void
	{
		try
		{
			if ($this->slots->claim($direction, $this->getToday()))
			{
				$this->writer->write($direction);
			}
		}
		catch (\Throwable $exception)
		{
			$this->writeToLog($exception);
		}
	}

	private function isCounted(?string $authType, bool $isSuccess): bool
	{
		return $isSuccess && in_array($authType, self::COUNTED_AUTH_TYPES, true) && $this->isCloud();
	}

	protected function isCloud(): bool
	{
		return ModuleManager::isModuleInstalled('bitrix24');
	}

	protected function getToday(): string
	{
		return date('Y-m-d');
	}

	private function writeToLog(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}
}
