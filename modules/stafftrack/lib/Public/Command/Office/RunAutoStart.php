<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\Service\NodeSettingsService;
use Bitrix\StaffTrack\Internal\Integration\Intranet\DayAbsenceReader;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushCommand;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushSender;
use Bitrix\StaffTrack\Internal\Integration\Timeman\DayAutoStartService;
use Bitrix\StaffTrack\Internal\Integration\Timeman\DayAutoStartTarget;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\CheckRateLimiter;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\DayStartAdmission;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\DayStartAnalytics;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\OfficeZoneMatch;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\OfficeZoneMatcher;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\ZoneMatch;
use Bitrix\StaffTrack\Provider\OptionProvider;

/**
 * The automatic start of the work day by a qualifying office zone (SC-004), and the question "is the employee in
 * an office now?" (AC-058) the same checks answer without a start. Only for the current user: the caller hands
 * him in.
 *
 * The checks go from the free ones to the costly ones: the admission of the portal and the employee, his consent to
 * the web presence and his acknowledgement of the automatic start (AC-020), the setting of a department of his, the
 * limit of the checks (AC-027) - the check at the start of the window passes it once per period, and one that comes
 * before the window is not taken - and the place against the zones of the portal (AC-039a). A start asks on top of
 * that the right to manage the own work time, the window and the working day of the target of work time tracking and
 * the absence of the day, which must be read (AC-043); then work time tracking starts the day under its own lock, the
 * first point of the day is written past the priority of the phone (AC-033) and every tab of the employee is told by
 * PULL.
 *
 * Nothing of a check is kept but the moment of the limit (AC-028): neither the place nor the answer. Every outcome is
 * an answer and none of them an error (AC-056); a refusal of the start is counted by the analytics without the
 * employee (AC-057). The answer carries `retryAfter`: the seconds the next check of the employee is not taken for -
 * zero when this one did not reach the limit, and the seconds until the window opens for a check at its start that
 * came before it by the clock of the client. Only such a check is `deferred`: it is not taken and is to be sent again
 * once the window opens. Any other answer to a check at the start of the window, a refusal among them, closes it for
 * the period: the next checks go by the regular limit.
 */
class RunAutoStart
{
	/** The day is started. */
	public const OUTCOME_STARTED = 'started';
	/** The place is in a zone of the portal: the answer of a check alone. */
	public const OUTCOME_IN_OFFICE = 'inOffice';
	/** The place is outside all office zones. */
	public const OUTCOME_NOT_IN_OFFICE = 'notInOffice';
	/** The place cannot be told: an accuracy wider than the zone or a point that is no place. */
	public const OUTCOME_UNKNOWN = 'unknown';
	/** Nothing is checked or started: a gate, the limit, the absence or work time tracking refused. */
	public const OUTCOME_SKIPPED = 'skipped';
	/** A parallel request is starting the day right now. */
	public const OUTCOME_BUSY = 'busy';

	private const REASON_NOT_ADMITTED = 'not_admitted';
	private const REASON_NO_CONSENT = 'no_consent';
	private const REASON_NOT_ACKNOWLEDGED = 'not_acknowledged';
	private const REASON_SETTING_OFF = 'setting_off';
	private const REASON_INVALID_POINT = 'invalid_point';
	private const REASON_NO_OFFICE = 'no_office';
	private const REASON_OUTSIDE = 'outside';
	private const REASON_UNCERTAIN = 'uncertain';
	private const REASON_NO_RIGHTS = 'no_rights';
	private const REASON_NO_TARGET = 'no_target';
	private const REASON_ABSENCE = 'absence';
	private const REASON_ABSENCE_UNKNOWN = 'absence_unknown';

	private const FLAG_ON = 'Y';

	private DayStartAdmission $admission;
	private OptionProvider $optionProvider;
	private CheckRateLimiter $rateLimiter;
	private OfficeZoneMatcher $zoneMatcher;
	private ?DayAbsenceReader $absenceReader;
	private DayAutoStartService $autoStart;
	private ?AcceptWebPresenceSignal $signal;
	private DayStartAnalytics $analytics;

	public function __construct(
		private readonly int $userId,
		?DayStartAdmission $admission = null,
		?OptionProvider $optionProvider = null,
		?CheckRateLimiter $rateLimiter = null,
		?OfficeZoneMatcher $zoneMatcher = null,
		?DayAbsenceReader $absenceReader = null,
		?DayAutoStartService $autoStart = null,
		?AcceptWebPresenceSignal $signal = null,
		?DayStartAnalytics $analytics = null,
	)
	{
		$this->admission = $admission ?? new DayStartAdmission();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->rateLimiter = $rateLimiter ?? new CheckRateLimiter();
		$this->zoneMatcher = $zoneMatcher ?? new OfficeZoneMatcher();
		$this->absenceReader = $absenceReader;
		$this->autoStart = $autoStart ?? new DayAutoStartService();
		$this->signal = $signal;
		$this->analytics = $analytics ?? new DayStartAnalytics();
	}

	/**
	 * @param bool $checkOnly answer where the employee is without starting the day
	 * @param bool $windowStart the check at the start of the window of the automatic start
	 * @return Result always successful, the data
	 *     {outcome: string, retryAfter: int, deferred: bool, recordId: ?int, startedAt: ?int}
	 */
	public function execute(
		float $latitude,
		float $longitude,
		float $accuracy,
		bool $checkOnly = false,
		bool $windowStart = false,
		?int $now = null,
	): Result
	{
		$now ??= time();

		$reason = $this->readGates();
		if ($reason !== null)
		{
			return $this->refuse(self::OUTCOME_SKIPPED, $reason, $checkOnly);
		}

		if (!AcceptWebPresenceSignal::isValidPoint($latitude, $longitude, $accuracy))
		{
			return $this->refuse(self::OUTCOME_UNKNOWN, self::REASON_INVALID_POINT, $checkOnly);
		}

		$target = $windowStart ? $this->autoStart->getTarget($this->userId, $now) : null;
		if ($target !== null && $now < $target->windowFrom)
		{
			// the clock of the client runs ahead: the check is not taken, so the pass of the period is kept for it
			return self::answer(self::OUTCOME_SKIPPED, $target->windowFrom - $now, deferred: true);
		}

		$retryAfter = $this->takeCheck($target, $now);
		if ($retryAfter > 0)
		{
			return self::answer(self::OUTCOME_SKIPPED, $retryAfter);
		}

		// the next check is not taken for the next ten minutes, the tab may keep that on a portal without a cache
		$retryAfter = CheckRateLimiter::INTERVAL_SEC;

		$match = $checkOnly
			? new OfficeZoneMatch($this->zoneMatcher->matchAnyOffice($latitude, $longitude, $accuracy))
			: $this->zoneMatcher->findOffice($latitude, $longitude, $accuracy)
		;
		if ($match->match === ZoneMatch::Inside)
		{
			return $checkOnly
				? self::answer(self::OUTCOME_IN_OFFICE, $retryAfter)
				: $this->start($latitude, $longitude, $accuracy, $match, $target, $now, $retryAfter)
			;
		}

		[$outcome, $reason] = match ($match->match)
		{
			ZoneMatch::Outside => [self::OUTCOME_NOT_IN_OFFICE, self::REASON_OUTSIDE],
			ZoneMatch::Uncertain => [self::OUTCOME_UNKNOWN, self::REASON_UNCERTAIN],
			ZoneMatch::NoOffice => [self::OUTCOME_SKIPPED, self::REASON_NO_OFFICE],
		};

		return $this->refuse($outcome, $reason, $checkOnly, $retryAfter);
	}

	/**
	 * Whether the setting is on in a department of the employee. The adapter of the structure is final; the seam is
	 * the method itself.
	 */
	protected function isDayAutoStartEnabled(): bool
	{
		return (new NodeSettingsService())->isDayAutoStartEnabled($this->userId);
	}

	protected function sendStartedPush(int $recordId, int $startedAt): void
	{
		PushSender::send(
			$this->userId,
			PushCommand::WEB_PRESENCE_AUTO_START,
			['recordId' => $recordId, 'startedAt' => $startedAt],
		);
	}

	private function readGates(): ?string
	{
		if ($this->userId <= 0 || !$this->admission->isAutoStartAdmitted($this->userId))
		{
			return self::REASON_NOT_ADMITTED;
		}

		if (!$this->isOptionOn(Option::WEB_PRESENCE_CONSENT))
		{
			return self::REASON_NO_CONSENT;
		}

		if (!$this->isOptionOn(Option::AUTO_START_INTRO_ACKNOWLEDGED))
		{
			return self::REASON_NOT_ACKNOWLEDGED;
		}

		if (!$this->isDayAutoStartEnabled())
		{
			return self::REASON_SETTING_OFF;
		}

		return null;
	}

	/**
	 * The check at the start of the window passes the limit once per period, and only while the window is open: the
	 * period is kept until the window closes. Any other check goes by the regular limit.
	 *
	 * @return int 0 when the check is taken, otherwise the seconds until the next one may be
	 */
	private function takeCheck(?DayAutoStartTarget $target, int $now): int
	{
		$passesAsWindowStart = $target !== null
			&& $target->isInWindow($now)
			&& $this->rateLimiter->acquireWindowStart($this->userId, $target->periodKey, $target->windowTo, $now)
		;

		return $passesAsWindowStart ? 0 : $this->rateLimiter->acquire($this->userId, $now);
	}

	private function start(
		float $latitude,
		float $longitude,
		float $accuracy,
		OfficeZoneMatch $match,
		?DayAutoStartTarget $target,
		int $now,
		int $retryAfter,
	): Result
	{
		if (!$this->autoStart->canManageOwnWorktime($this->userId))
		{
			return $this->refuse(self::OUTCOME_SKIPPED, self::REASON_NO_RIGHTS, false, $retryAfter);
		}

		$target ??= $this->autoStart->getTarget($this->userId, $now);
		$reason = $target === null ? self::REASON_NO_TARGET : $this->findTargetRefusal($target, $now);
		if ($reason !== null)
		{
			return $this->refuse(self::OUTCOME_SKIPPED, $reason, false, $retryAfter);
		}

		$started = $this->autoStart->start($this->userId, $now);
		if (!$started->isSuccess())
		{
			$error = $started->getErrors()[0] ?? null;
			$reason = (string)($error?->getCode() ?? DayAutoStartService::REFUSAL_FAILED);

			return $reason === DayAutoStartService::REFUSAL_BUSY
				? self::answer(self::OUTCOME_BUSY, $retryAfter)
				: $this->refuse(self::OUTCOME_SKIPPED, $reason, false, $retryAfter)
			;
		}

		$recordId = (int)$started->getData()['recordId'];
		$startedAt = (int)$started->getData()['startedAt'];

		$this->writeFirstPoint($latitude, $longitude, $accuracy, $now, $match);
		$this->tellTabs($recordId, $startedAt);
		$this->analytics->sendAutoStarted();

		return self::answer(self::OUTCOME_STARTED, $retryAfter, $recordId, $startedAt);
	}

	/**
	 * The window and the working day are asked of the target before the lock of work time tracking is taken; the
	 * command asks them again under it, with the device and the state of the day. The absence is read for the date
	 * of the period: a night shift belongs to the date it starts on.
	 */
	private function findTargetRefusal(DayAutoStartTarget $target, int $now): ?string
	{
		if (!$target->isInWindow($now))
		{
			return DayAutoStartService::REFUSAL_OUT_OF_WINDOW;
		}

		if (!$target->isWorkingDay)
		{
			return DayAutoStartService::REFUSAL_NOT_WORKING_DAY;
		}

		$day = $target->getPeriodDate();
		$absence = $day === null ? null : $this->getAbsenceReader()->hasAbsence($this->userId, $day);
		if ($absence !== false)
		{
			return $absence === null ? self::REASON_ABSENCE_UNKNOWN : self::REASON_ABSENCE;
		}

		return null;
	}

	/**
	 * The day is started already: a point that fails to be written leaves it as it is, the web presence writes the
	 * next one.
	 */
	private function writeFirstPoint(
		float $latitude,
		float $longitude,
		float $accuracy,
		int $now,
		OfficeZoneMatch $match,
	): void
	{
		try
		{
			$result = $this->getSignal()->executeAutoStartPoint($latitude, $longitude, $accuracy, $now, $match);
			if ($result->isSuccess() && ($result->getData()['rejection'] ?? null) === null)
			{
				return;
			}
		}
		catch (\Throwable)
		{
			// Work time tracking already started the day.
		}

		$this->analytics->sendFirstPointWriteFailure();
	}

	private function tellTabs(int $recordId, int $startedAt): void
	{
		try
		{
			$this->sendStartedPush($recordId, $startedAt);
		}
		catch (\Throwable)
		{
			// the tabs read the state of the day again within the time to live of their cache
		}
	}

	private function refuse(string $outcome, string $reason, bool $checkOnly, int $retryAfter = 0): Result
	{
		if (!$checkOnly)
		{
			$this->analytics->sendAutoStartRefusal($reason);
		}

		return self::answer($outcome, $retryAfter);
	}

	private static function answer(
		string $outcome,
		int $retryAfter,
		?int $recordId = null,
		?int $startedAt = null,
		bool $deferred = false,
	): Result
	{
		return (new Result())->setData([
			'outcome' => $outcome,
			'retryAfter' => $retryAfter,
			'deferred' => $deferred,
			'recordId' => $recordId,
			'startedAt' => $startedAt,
		]);
	}

	private function isOptionOn(Option $option): bool
	{
		return $this->optionProvider->getOption($this->userId, $option)?->getValue() === self::FLAG_ON;
	}

	private function getAbsenceReader(): DayAbsenceReader
	{
		return $this->absenceReader ??= new DayAbsenceReader();
	}

	private function getSignal(): AcceptWebPresenceSignal
	{
		return $this->signal ??= new AcceptWebPresenceSignal($this->userId);
	}
}
