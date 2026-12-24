<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

use Bitrix\Main\Analytics\AnalyticsEvent;

/**
 * Server events of the start of the work day from the office, next to the events the web presence sends from the
 * browser under the same tool and category.
 *
 * What happened before the day began is counted only in total (AC-057): a refusal of the automatic start and a start
 * blocked outside the offices carry the user id zero, set on purpose - an event left without one is given the current
 * user on sending. A parameter of an event is `name_value` with one underscore, so a value made of words joined by
 * underscores goes in camel case.
 */
class DayStartAnalytics
{
	private const TOOL = 'checkin';
	private const CATEGORY = 'web_presence';

	private const EVENT_AUTO_START = 'auto_start';
	private const EVENT_OFFICE_ONLY_START = 'office_only_start';

	private const TYPE_REFUSED = 'refused';
	private const TYPE_STARTED = 'started';
	private const TYPE_FIRST_POINT_WRITE_FAILED = 'first_point_write_failed';
	private const TYPE_BLOCKED = 'blocked';
	private const TYPE_START_PREFIX = 'start_';

	private const ANONYMOUS_USER_ID = 0;

	/**
	 * @param string $reason why the automatic start did not happen, words joined by underscores
	 */
	public function sendAutoStartRefusal(string $reason): void
	{
		$this->trySend(function () use ($reason): AnalyticsEvent {
			return $this->createEvent(self::EVENT_AUTO_START, self::TYPE_REFUSED)
				->setP1($this->parameter('reason', $reason))
				->setUserId(self::ANONYMOUS_USER_ID)
			;
		});
	}

	public function sendAutoStarted(): void
	{
		$this->trySend(fn (): AnalyticsEvent => $this->createEvent(self::EVENT_AUTO_START, self::TYPE_STARTED));
	}

	public function sendFirstPointWriteFailure(): void
	{
		$this->trySend(
			fn (): AnalyticsEvent => $this->createEvent(self::EVENT_AUTO_START, self::TYPE_FIRST_POINT_WRITE_FAILED)
				->setUserId(self::ANONYMOUS_USER_ID),
		);
	}

	public function sendOfficeOnlyBlocked(): void
	{
		$this->trySend(
			fn (): AnalyticsEvent => $this->createEvent(self::EVENT_OFFICE_ONLY_START, self::TYPE_BLOCKED)
				->setUserId(self::ANONYMOUS_USER_ID)
			,
		);
	}

	/**
	 * A manual start let through with the status of its place: the day is started, its employee is known.
	 *
	 * @param string $status the status of the place of the start, `unknown` or `denied`
	 */
	public function sendOfficeOnlyStatus(string $status): void
	{
		$this->trySend(
			fn (): AnalyticsEvent => $this->createEvent(
				self::EVENT_OFFICE_ONLY_START,
				self::TYPE_START_PREFIX . $status,
			),
		);
	}

	protected function send(AnalyticsEvent $event): void
	{
		$event->send();
	}

	/**
	 * @param \Closure(): AnalyticsEvent $build
	 */
	private function trySend(\Closure $build): void
	{
		try
		{
			$this->send($build());
		}
		catch (\Throwable)
		{
			// The start is decided already: a lost event must not turn the decision into a failure.
		}
	}

	private function createEvent(string $event, string $type): AnalyticsEvent
	{
		return (new AnalyticsEvent($event, self::TOOL, self::CATEGORY))->setType($type);
	}

	private function parameter(string $name, string $value): string
	{
		return $name . '_' . lcfirst(str_replace('_', '', ucwords($value, '_')));
	}
}
