<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\Service\NodeSettingsService;
use Bitrix\StaffTrack\Internal\Integration\Intranet\DayAbsenceReader;
use Bitrix\StaffTrack\Internal\Integration\Timeman\DayAutoStartService;
use Bitrix\StaffTrack\Internal\Integration\Timeman\DayAutoStartTarget;
use Bitrix\StaffTrack\Internal\Integration\Timeman\TimeZoneService;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\DayStartAdmission;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\OfficeOnlyStartGuard;
use Bitrix\StaffTrack\Provider\OptionProvider;

/**
 * The start of the work day from the office as the web client of the employee reads it: whether the automatic start
 * works for him and the window of its period (SC-004), whether a manual start is weighed against the offices
 * (SC-008), which window of the employee is due (SC-003) and the notice of the day started by itself.
 *
 * The automatic start works for the employee admitted to it who has not switched the marks from the computer off
 * (AC-046), has the setting on in a department of his, may manage his own work time, and whose schedule lets the day
 * start from a browser (AC-031). Only then the window of the period is given; a day off, an absence or one that could
 * not be read is no working day of it (AC-043).
 *
 * Of the windows of the employee one is due at a time, and none of them once he acknowledged the automatic start:
 * the invitation while there is no consent, the window "Got it" once the consent is given (AC-020). Either is offered
 * once a calendar day of the employee (AC-018). Three postponements close the invitation (AC-019); the postponements
 * are counted for the moment the setting was switched on, and a counter of an earlier moment counts nothing. The
 * window "Got it" is not put off and is counted at its show, so the postponements of the invitation do not close it:
 * a consent given later, from the row of the work time card as well (AC-017, AC-046), still leads to the start by
 * itself. The client shows the window "Got it" only where the browser has the permission and the invitation otherwise
 * (AC-021), while the invitation is still allowed. Until the acknowledgement the place before the start of the day is
 * not checked (AC-020), and the state tells the client so. The notice tells about the automatic start of the current
 * period while its day goes on, until a tab has shown it, and for no more than the first two of them (AC-035,
 * AC-036).
 *
 * Nothing is written here: the shown windows are registered by the command RegisterAutoStartWindow.
 *
 * @phpstan-type AutoStartState array{
 *     enabled: bool,
 *     officeOnlyStart: bool,
 *     windowFrom: ?int,
 *     windowTo: ?int,
 *     periodKey: ?string,
 *     dayState: ?string,
 *     isWorkingDay: bool,
 *     isAutoStartedInPeriod: bool,
 *     intro: string,
 *     isAcknowledged: bool,
 *     isInviteAllowed: bool,
 *     notice: array{recordId: int, startedAt: int}|null,
 *     stateTtlSec: int,
 * }
 */
class AutoStartStateProvider
{
	/** The client reads the state again no later than this while the day may start by itself (AC-013). */
	public const STATE_TTL_SEC = 1800;

	public const INTRO_NONE = 'none';
	public const INTRO_INVITE = 'invite';
	public const INTRO_ACKNOWLEDGE = 'acknowledge';

	public const INTRO_POSTPONEMENT_LIMIT = 3;
	public const NOTICE_LIMIT = 2;

	private const FLAG_ON = 'Y';
	private const CONSENT_REVOKED = 'N';

	private const RUNNING_DAY_STATES = [DayAutoStartTarget::DAY_STATE_OPENED, DayAutoStartTarget::DAY_STATE_PAUSED];

	private OptionProvider $optionProvider;
	private OfficeOnlyStartProvider $officeOnlyStartProvider;

	public function __construct(
		private ?DayStartAdmission $admission = null,
		?OptionProvider $optionProvider = null,
		private ?DayAutoStartService $autoStart = null,
		?OfficeOnlyStartGuard $officeOnlyStartGuard = null,
		private ?DayAbsenceReader $absenceReader = null,
		private ?TimeZoneService $timeZoneService = null,
	)
	{
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->officeOnlyStartProvider = new OfficeOnlyStartProvider($officeOnlyStartGuard);
	}

	/**
	 * @return AutoStartState|null null where the start of the day from the office does not work on the portal
	 */
	public function getState(int $userId, ?int $now = null): ?array
	{
		$now ??= time();

		if ($userId <= 0 || !$this->getAdmission()->isPortalAdmitted())
		{
			return null;
		}

		$officeOnlyStart = $this->officeOnlyStartProvider->isEffective($userId, $now);

		$options = $this->optionProvider->getUserOptions($userId);
		$value = static fn (Option $option): ?string => ($options[$option->value] ?? null)?->getValue();

		$target = $this->findAutoStartTarget($userId, $now, $value(Option::WEB_PRESENCE_CONSENT));
		if ($target === null)
		{
			return self::state($officeOnlyStart);
		}

		return self::state(
			$officeOnlyStart,
			$target,
			$this->isWorkingDay($userId, $target),
			$this->resolveIntro($userId, $now, $value),
			$this->resolveNotice($target, $value),
		);
	}

	/**
	 * Whether the setting is on in a department of the employee. The adapter of the structure is final; the seam is
	 * the method itself.
	 */
	protected function isDayAutoStartEnabled(int $userId): bool
	{
		return (new NodeSettingsService())->isDayAutoStartEnabled($userId);
	}

	/**
	 * The moment the setting was switched on for the employee, which the postponements are counted for.
	 */
	protected function getDayAutoStartEnabledSince(int $userId): ?int
	{
		return (new NodeSettingsService())->getDayAutoStartEnabledSince($userId);
	}

	/**
	 * The target of the period while the automatic start works for the employee, the free conditions first.
	 */
	private function findAutoStartTarget(int $userId, int $now, ?string $consent): ?DayAutoStartTarget
	{
		if ($consent === self::CONSENT_REVOKED || !$this->getAdmission()->isAutoStartAdmitted($userId))
		{
			return null;
		}

		if (!$this->isDayAutoStartEnabled($userId) || !$this->getAutoStart()->canManageOwnWorktime($userId))
		{
			return null;
		}

		$target = $this->getAutoStart()->getTarget($userId, $now);

		return $target !== null && $target->isBrowserStartAllowed ? $target : null;
	}

	/**
	 * The absence matters while the day of the period may still start: it is read for the date of the period, and
	 * an absence that could not be read leaves no automatic start, as for the start itself.
	 */
	private function isWorkingDay(int $userId, DayAutoStartTarget $target): bool
	{
		if (!$target->isWorkingDay || $target->dayState !== DayAutoStartTarget::DAY_STATE_NONE)
		{
			return $target->isWorkingDay;
		}

		$day = $target->getPeriodDate();

		return $day !== null && $this->getAbsenceReader()->hasAbsence($userId, $day) === false;
	}

	/**
	 * The window of the employee due now, whether he has acknowledged the automatic start and whether the invitation
	 * may be shown today.
	 *
	 * @param callable(Option): ?string $value
	 * @return array{intro: string, isAcknowledged: bool, isInviteAllowed: bool}
	 */
	private function resolveIntro(int $userId, int $now, callable $value): array
	{
		if ($value(Option::AUTO_START_INTRO_ACKNOWLEDGED) === self::FLAG_ON)
		{
			return ['intro' => self::INTRO_NONE, 'isAcknowledged' => true, 'isInviteAllowed' => false];
		}

		if ($value(Option::AUTO_START_INTRO_SHOWN_DATE) === $this->getLocalDate($userId, $now))
		{
			return ['intro' => self::INTRO_NONE, 'isAcknowledged' => false, 'isInviteAllowed' => false];
		}

		$postponedCount = $this->countPostponements(
			$value(Option::AUTO_START_INTRO_POSTPONED_COUNT),
			$value(Option::AUTO_START_INTRO_EPOCH),
			$this->getDayAutoStartEnabledSince($userId),
		);
		$isInviteAllowed = $postponedCount < self::INTRO_POSTPONEMENT_LIMIT;

		$intro = match (true)
		{
			$value(Option::WEB_PRESENCE_CONSENT) === self::FLAG_ON => self::INTRO_ACKNOWLEDGE,
			$isInviteAllowed => self::INTRO_INVITE,
			default => self::INTRO_NONE,
		};

		return ['intro' => $intro, 'isAcknowledged' => false, 'isInviteAllowed' => $isInviteAllowed];
	}

	/**
	 * The postponements counted for the moment the setting was switched on; those of an earlier moment count nothing.
	 * The command registering the windows counts them by the same rule.
	 */
	public static function countPostponements(?string $count, ?string $epoch, ?int $enabledSince): int
	{
		if ($enabledSince === null || $epoch !== (string)$enabledSince)
		{
			return 0;
		}

		return max(0, (int)$count);
	}

	/**
	 * @param callable(Option): ?string $value
	 * @return array{recordId: int, startedAt: int}|null
	 */
	private function resolveNotice(DayAutoStartTarget $target, callable $value): ?array
	{
		$recordId = $target->autoStartRecordId;
		$startedAt = $target->autoStartedAt;

		if ($recordId === null || $recordId <= 0 || $startedAt === null)
		{
			return null;
		}

		if (!in_array($target->dayState, self::RUNNING_DAY_STATES, true))
		{
			return null;
		}

		$isShown = $value(Option::AUTO_START_NOTICE_RECORD_ID) === (string)$recordId;
		if ($isShown || (int)$value(Option::AUTO_START_NOTICE_COUNT) >= self::NOTICE_LIMIT)
		{
			return null;
		}

		return ['recordId' => $recordId, 'startedAt' => $startedAt];
	}

	/**
	 * The calendar date of the employee at the moment, in the zone work time tracking keeps his day in; without
	 * work time tracking the date of the server.
	 */
	private function getLocalDate(int $userId, int $now): string
	{
		$offset = $this->getTimeZoneService()->getEmployeeOffsetFromServer($userId, $now);

		return date('Y-m-d', $now + ($offset ?? 0));
	}

	/**
	 * @param array{intro: string, isAcknowledged: bool, isInviteAllowed: bool}|null $intro
	 * @param array{recordId: int, startedAt: int}|null $notice
	 * @return AutoStartState
	 */
	private static function state(
		bool $officeOnlyStart,
		?DayAutoStartTarget $target = null,
		bool $isWorkingDay = false,
		?array $intro = null,
		?array $notice = null,
	): array
	{
		return [
			'enabled' => $target !== null,
			'officeOnlyStart' => $officeOnlyStart,
			'windowFrom' => $target?->windowFrom,
			'windowTo' => $target?->windowTo,
			'periodKey' => $target?->periodKey,
			'dayState' => $target?->dayState,
			'isWorkingDay' => $isWorkingDay,
			'isAutoStartedInPeriod' => $target !== null && $target->isAutoStartedInPeriod,
			'intro' => $intro['intro'] ?? self::INTRO_NONE,
			'isAcknowledged' => $intro['isAcknowledged'] ?? false,
			'isInviteAllowed' => $intro['isInviteAllowed'] ?? false,
			'notice' => $notice,
			'stateTtlSec' => self::STATE_TTL_SEC,
		];
	}

	private function getAdmission(): DayStartAdmission
	{
		return $this->admission ??= new DayStartAdmission();
	}

	private function getAutoStart(): DayAutoStartService
	{
		return $this->autoStart ??= new DayAutoStartService();
	}

	private function getAbsenceReader(): DayAbsenceReader
	{
		return $this->absenceReader ??= new DayAbsenceReader();
	}

	private function getTimeZoneService(): TimeZoneService
	{
		return $this->timeZoneService ??= ServiceLocator::getInstance()->get(TimeZoneService::class);
	}
}
