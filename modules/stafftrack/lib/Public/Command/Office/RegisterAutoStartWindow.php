<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\Service\NodeSettingsService;
use Bitrix\StaffTrack\Internal\Integration\Timeman\TimeZoneService;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\DayStartAdmission;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Provider\AutoStartStateProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInSettingsProvider;
use Bitrix\StaffTrack\Service\OptionService;

/**
 * What became of a window of the automatic start the web client of the employee has shown, by the rules
 * {@see AutoStartStateProvider} offers the windows by. Only for the current user: the caller hands him in.
 *
 * The invitation (SC-003) is registered when it is shown - once a calendar day of the employee, so a second show of the
 * same day is refused and the tab that made it closes the window (AC-018) - and when it is postponed: three
 * postponements counted for the moment the setting was switched on close it (AC-019). The access granted from it
 * stands for the acknowledgement of the automatic start. The window "Got it" sets the acknowledgement once and for
 * all at its show: its closing counts as well (AC-020). The notice of a day started by itself is counted once per
 * record, and no more than the first two of them (AC-035, AC-036).
 *
 * Every write that two tabs could make at once is conditional on the value read before it: of a race one write wins
 * and the other one counts nothing.
 */
class RegisterAutoStartWindow
{
	public const WINDOW_INTRO = 'intro';
	public const WINDOW_ACKNOWLEDGE = 'acknowledge';
	public const WINDOW_NOTICE = 'notice';

	public const OUTCOME_SHOWN = 'shown';
	public const OUTCOME_POSTPONED = 'postponed';
	public const OUTCOME_GRANTED = 'granted';

	/** An unknown window, an outcome it has not, or a notice without its record. */
	public const ERROR_INVALID = 'STAFFTRACK_AUTO_START_WINDOW_INVALID';
	/** The invitation has been shown this calendar day of the employee already. */
	public const ERROR_REPEATED = 'STAFFTRACK_AUTO_START_WINDOW_REPEATED';

	private const OUTCOMES = [
		self::WINDOW_INTRO => [self::OUTCOME_SHOWN, self::OUTCOME_POSTPONED, self::OUTCOME_GRANTED],
		self::WINDOW_ACKNOWLEDGE => [self::OUTCOME_SHOWN],
		self::WINDOW_NOTICE => [self::OUTCOME_SHOWN],
	];

	private const FLAG_ON = 'Y';

	private OptionService $optionService;
	private OptionProvider $optionProvider;

	public function __construct(
		private readonly int $userId,
		private ?DayStartAdmission $admission = null,
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
		private ?TimeZoneService $timeZoneService = null,
	)
	{
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
	}

	/**
	 * @param string $window one of WINDOW_*
	 * @param string $outcome one of OUTCOME_* the window has
	 * @param int|null $recordId the record of the day the notice told about
	 */
	public function execute(string $window, string $outcome, ?int $recordId = null, ?int $now = null): Result
	{
		$now ??= time();

		$isNotice = $window === self::WINDOW_NOTICE;
		if (!in_array($outcome, self::OUTCOMES[$window] ?? [], true) || ($isNotice && (int)$recordId <= 0))
		{
			return self::fail('The window of the automatic start has no such outcome', self::ERROR_INVALID);
		}

		if ($this->userId <= 0 || !$this->getAdmission()->isPortalAdmitted())
		{
			return self::fail(
				'The start of the work day from the office is not available',
				CheckInSettingsProvider::ERROR_DAY_START_NOT_AVAILABLE,
			);
		}

		$this->optionProvider->invalidateCache($this->userId);

		try
		{
			return match (true)
			{
				$isNotice => $this->registerNotice((int)$recordId),
				$window === self::WINDOW_ACKNOWLEDGE, $outcome === self::OUTCOME_GRANTED => $this->acknowledge(),
				$outcome === self::OUTCOME_POSTPONED => $this->postponeIntro($now),
				default => $this->showIntro($now),
			};
		}
		finally
		{
			$this->optionProvider->invalidateCache($this->userId);
		}
	}

	/**
	 * The moment the setting was switched on for the employee. The adapter of the structure is final; the seam is
	 * the method itself.
	 */
	protected function getDayAutoStartEnabledSince(): ?int
	{
		return (new NodeSettingsService())->getDayAutoStartEnabledSince($this->userId);
	}

	private function showIntro(int $now): Result
	{
		$today = $this->getLocalDate($now);
		$shownDate = $this->read(Option::AUTO_START_INTRO_SHOWN_DATE);

		if ($shownDate === $today || !$this->replace(Option::AUTO_START_INTRO_SHOWN_DATE, $shownDate, $today))
		{
			return self::fail('The invitation has been shown today already', self::ERROR_REPEATED);
		}

		return new Result();
	}

	/**
	 * A postponed invitation was shown, whether its show reached the server or not, so the day is marked with it.
	 */
	private function postponeIntro(int $now): Result
	{
		$this->optionService->save($this->userId, Option::AUTO_START_INTRO_SHOWN_DATE, $this->getLocalDate($now));

		$enabledSince = $this->getDayAutoStartEnabledSince();
		if ($enabledSince === null)
		{
			return new Result();
		}

		$epoch = (string)$enabledSince;
		$storedEpoch = $this->read(Option::AUTO_START_INTRO_EPOCH);
		$storedCount = $this->read(Option::AUTO_START_INTRO_POSTPONED_COUNT);

		$count = AutoStartStateProvider::countPostponements($storedCount, $storedEpoch, $enabledSince);
		if ($count >= AutoStartStateProvider::INTRO_POSTPONEMENT_LIMIT)
		{
			return new Result();
		}

		// the counter goes first: a reader that meets the new one under the old moment counts nothing for a while
		$isCounted = $this->replace(Option::AUTO_START_INTRO_POSTPONED_COUNT, $storedCount, (string)($count + 1));
		if ($isCounted && $storedEpoch !== $epoch)
		{
			$this->optionService->save($this->userId, Option::AUTO_START_INTRO_EPOCH, $epoch);
		}

		return new Result();
	}

	private function acknowledge(): Result
	{
		$this->optionService->save($this->userId, Option::AUTO_START_INTRO_ACKNOWLEDGED, self::FLAG_ON);

		return new Result();
	}

	/**
	 * The record is swapped first: of two tabs that showed the notice of one record only the one that swapped it
	 * counts the show.
	 */
	private function registerNotice(int $recordId): Result
	{
		$storedRecordId = $this->read(Option::AUTO_START_NOTICE_RECORD_ID);
		$count = max(0, (int)$this->read(Option::AUTO_START_NOTICE_COUNT));

		if ($storedRecordId === (string)$recordId || $count >= AutoStartStateProvider::NOTICE_LIMIT)
		{
			return new Result();
		}

		if ($this->replace(Option::AUTO_START_NOTICE_RECORD_ID, $storedRecordId, (string)$recordId))
		{
			$this->optionService->save($this->userId, Option::AUTO_START_NOTICE_COUNT, (string)($count + 1));
		}

		return new Result();
	}

	/**
	 * Writes the value while the stored one is still the one read before.
	 *
	 * @return bool whether the value is the stored one now by this write
	 */
	private function replace(Option $option, ?string $stored, string $value): bool
	{
		if ($stored === null)
		{
			return $this->optionService->insertIfAbsent($this->userId, $option, $value);
		}

		// storing the value a row holds already is not told from a lost race by every database
		return $stored === $value || $this->optionService->replaceIfEquals($this->userId, $option, $stored, $value);
	}

	private function read(Option $option): ?string
	{
		return $this->optionProvider->getOption($this->userId, $option)?->getValue();
	}

	/**
	 * The calendar date of the employee at the moment, the way {@see AutoStartStateProvider} reads it.
	 */
	private function getLocalDate(int $now): string
	{
		$offset = $this->getTimeZoneService()->getEmployeeOffsetFromServer($this->userId, $now);

		return date('Y-m-d', $now + ($offset ?? 0));
	}

	private static function fail(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}

	private function getAdmission(): DayStartAdmission
	{
		return $this->admission ??= new DayStartAdmission();
	}

	private function getTimeZoneService(): TimeZoneService
	{
		return $this->timeZoneService ??= ServiceLocator::getInstance()->get(TimeZoneService::class);
	}
}
