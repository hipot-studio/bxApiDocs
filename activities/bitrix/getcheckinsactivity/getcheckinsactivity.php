<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Public\Provider\CheckInDaySummaryProvider;

/**
 * The route of an employee for a window, as the lines an evening report shows.
 *
 * Check-ins belong to `stafftrack`, which is not required here. Nothing to read is not a failure to read:
 * without the module, without the public provider and outside the rollout the node answers as a day with
 * no points in it - `Succeeded` true and an empty list - so a portal that never had check-ins is never
 * told its report is incomplete. `Succeeded` false is left to a read that actually broke, and even then
 * no error is raised: an error would cancel the node, and the report would never reach its message.
 */
class CBPGetCheckInsActivity extends BaseActivity implements IBPConfigurableActivity
{
	private const CHECK_IN_USER = 'CheckInUser';
	private const CHECK_IN_FROM = 'CheckInFrom';
	private const CHECK_IN_TO = 'CheckInTo';
	private const CHECK_IN_LIMIT = 'CheckInLimit';

	private const RETURN_COUNT = 'CheckInsCount';
	private const RETURN_DETAILS_BB_LIST = 'CHECK_INS_DETAILS_BB_LIST';
	private const RETURN_BLOCK_ITEMS_JSON = 'CHECK_INS_BLOCK_ITEMS_JSON';
	private const RETURN_TRUNCATED = 'CheckInsTruncated';
	private const RETURN_SUCCEEDED = 'Succeeded';

	private const STAFFTRACK_MODULE_ID = 'stafftrack';
	private const LIMIT_MAX = 500;
	private const ADDRESS_MAX_LENGTH = 200;
	private const SECONDS_IN_MINUTE = 60;
	private const SECONDS_IN_HOUR = 3600;
	private const LIST_ITEM_PREFIX = '- ';
	private const TIME_ADDRESS_SEPARATOR = " \u{2014} ";
	private const EMPTY_BLOCK_ITEMS_JSON = '[]';

	protected static $requiredModules = [];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			self::CHECK_IN_USER => null,
			self::CHECK_IN_FROM => null,
			self::CHECK_IN_TO => null,
			self::CHECK_IN_LIMIT => null,

			self::RETURN_COUNT => 0,
			self::RETURN_DETAILS_BB_LIST => '',
			self::RETURN_BLOCK_ITEMS_JSON => self::EMPTY_BLOCK_ITEMS_JSON,
			self::RETURN_TRUNCATED => false,
			self::RETURN_SUCCEEDED => false,
		];

		$this->setPropertiesTypes([
			self::CHECK_IN_USER => ['Type' => FieldType::USER],
			self::CHECK_IN_FROM => ['Type' => FieldType::DATETIME],
			self::CHECK_IN_TO => ['Type' => FieldType::DATETIME],
			self::CHECK_IN_LIMIT => ['Type' => FieldType::INT],
			self::RETURN_COUNT => ['Type' => FieldType::INT],
			self::RETURN_DETAILS_BB_LIST => ['Type' => FieldType::TEXT],
			self::RETURN_BLOCK_ITEMS_JSON => ['Type' => FieldType::TEXT],
			self::RETURN_TRUNCATED => ['Type' => FieldType::BOOL],
			self::RETURN_SUCCEEDED => ['Type' => FieldType::BOOL],
		]);
	}

	protected function reInitialize(): void
	{
		$this->setEmptyResult();

		parent::reInitialize();
	}

	/**
	 * Never answers with an error: an error cancels the node, and the report of the day would stop before
	 * its message. A day nobody could read leaves the node exactly as it was reinitialized - the section
	 * is simply not drawn, and the flow follows the output link as it does after any other node.
	 */
	protected function internalExecute(): ErrorCollection
	{
		$this->setEmptyResult();

		try
		{
			$userId = (int)CBPHelper::extractFirstUser($this->{self::CHECK_IN_USER}, $this->getDocumentId());
			$this->publishSummary(
				$this->readSummary(
					$userId,
					(int)CBPHelper::makeTimestamp($this->{self::CHECK_IN_FROM}),
					(int)CBPHelper::makeTimestamp($this->{self::CHECK_IN_TO}),
					$this->getLimit(),
				),
				$userId,
			);
		}
		catch (\Throwable $exception)
		{
			$this->setEmptyResult();
			// The flow goes on either way, so without this line a broken read leaves the report a section
			// short and nothing anywhere to say why. Written to the log of the run, it cancels nothing.
			$this->logError($exception->getMessage());
		}

		return new ErrorCollection();
	}

	/**
	 * @param array{points?: array, timezoneOffset?: int, hasMore?: bool} $summary
	 */
	private function publishSummary(array $summary, int $userId): void
	{
		$points = is_array($summary['points'] ?? null) ? $summary['points'] : [];
		$lines = $this->buildLines(
			$points,
			(int)($summary['timezoneOffset'] ?? 0),
			$points === [] ? null : $this->resolveEmployeeTimeZone(
				$userId,
				(int)($points[0]['time'] ?? 0),
				(int)($summary['timezoneOffset'] ?? 0),
			),
		);

		$this->setProperty(self::RETURN_COUNT, count($lines));
		$this->setProperty(
			self::RETURN_DETAILS_BB_LIST,
			implode("\n", array_map(static fn(string $line): string => self::LIST_ITEM_PREFIX . $line, $lines)),
		);
		$this->setProperty(
			self::RETURN_BLOCK_ITEMS_JSON,
			Json::encode(
				array_map(static fn(string $line): array => ['text' => $line], $lines),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
			),
		);
		$this->setProperty(self::RETURN_TRUNCATED, (bool)($summary['hasMore'] ?? false));
		$this->setProperty(self::RETURN_SUCCEEDED, true);
	}

	/**
	 * A portal that cannot answer about check-ins at all answers about a day without them: the summary is
	 * empty, and only an exception thrown from here means the read itself broke.
	 *
	 * @return array{points: array, timezoneOffset: int, hasMore: bool}
	 */
	protected function readSummary(int $userId, int $fromTimestamp, int $toTimestamp, int $limit): array
	{
		if ($userId <= 0 || !$this->isStaffTrackAvailable())
		{
			return self::emptySummary();
		}

		return (new CheckInDaySummaryProvider())
			->getRouteSummary($userId, $fromTimestamp, $toTimestamp, $limit)
		;
	}

	/**
	 * @return array{points: array, timezoneOffset: int, hasMore: bool}
	 */
	private static function emptySummary(): array
	{
		return [
			'points' => [],
			'timezoneOffset' => 0,
			'hasMore' => false,
		];
	}

	protected function isStaffTrackAvailable(): bool
	{
		return Loader::includeModule(self::STAFFTRACK_MODULE_ID)
			&& class_exists(CheckInDaySummaryProvider::class)
		;
	}

	/**
	 * The report is a message to the employee, so its times follow the zone of the employee, summer time
	 * included. The summary carries a single offset for the whole day, taken at one moment: a switch of
	 * summer time inside the day, on either side, would put the points beyond it an hour off.
	 */
	private function formatTime(int $timestamp, int $timezoneOffset, ?\DateTimeZone $employeeZone): string
	{
		if ($employeeZone !== null)
		{
			return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($employeeZone)->format('H:i');
		}

		// The offset of the summary is that of the employee against the server, not against UTC, so the
		// offset of the server is added back. It is taken at the point itself: read at the shifted moment,
		// a point near the summer time switch of the server would be an hour off.
		return gmdate('H:i', $timestamp + $timezoneOffset + (int)date('Z', $timestamp));
	}

	/**
	 * Only a real zone with its rules counts, and only while it is the zone the check-ins were made in. The
	 * summary keeps the offset stored with the check-in, and the timeline of the day shows it; a profile
	 * changed since then, after a trip or by a browser in another zone, would set the report apart from
	 * the timeline. Such a zone gives a different offset at the first point, and the line keeps the summary.
	 */
	private function resolveEmployeeTimeZone(int $userId, int $firstPointTime, int $timezoneOffset): ?\DateTimeZone
	{
		if ($userId <= 0)
		{
			return null;
		}

		$zoneId = $this->readEmployeeTimeZoneId($userId);
		if ($zoneId === '' || !in_array($zoneId, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true))
		{
			return null;
		}

		$zone = new \DateTimeZone($zoneId);
		$offsetAtFirstPoint = $zone->getOffset(new \DateTimeImmutable('@' . $firstPointTime))
			- (int)date('Z', $firstPointTime)
		;

		return $offsetAtFirstPoint === $timezoneOffset ? $zone : null;
	}

	/**
	 * The zone of the current user lives in the session and, when chosen automatically, in the cookie
	 * of the browser; that of anyone else only in the profile. A portal with time zones turned off has
	 * none for anybody, and the summary then carries no offset either.
	 */
	protected function readEmployeeTimeZoneId(int $userId): string
	{
		global $USER;

		if (!\CTimeZone::OptionEnabled())
		{
			return '';
		}

		if (is_object($USER) && (int)$USER->GetID() === $userId)
		{
			$zoneId = (string)$USER->GetParam('TIME_ZONE');
			if ($zoneId === '' && \CTimeZone::IsAutoTimeZone($USER->GetParam('AUTO_TIME_ZONE')))
			{
				$zoneId = (string)\CTimeZone::getTzCookie();
			}

			return $zoneId;
		}

		$user = UserTable::getRow([
			'select' => ['TIME_ZONE'],
			'filter' => ['=ID' => $userId],
		]);

		return (string)($user['TIME_ZONE'] ?? '');
	}

	/**
	 * @param array<int, array{time?: int, address?: string, durationSec?: ?int}> $points
	 * @return array<int, string>
	 */
	private function buildLines(array $points, int $timezoneOffset, ?\DateTimeZone $employeeZone): array
	{
		$lines = [];
		foreach ($points as $point)
		{
			$time = $this->formatTime((int)($point['time'] ?? 0), $timezoneOffset, $employeeZone);
			$address = $this->normalizeAddress((string)($point['address'] ?? ''));
			$duration = $this->formatDuration($point['durationSec'] ?? null);

			$line = $address === '' ? $time : $time . self::TIME_ADDRESS_SEPARATOR . $address;
			$lines[] = $duration === '' ? $line : $line . ' (' . $duration . ')';
		}

		return $lines;
	}

	/**
	 * The lines go into a BB-code message, where a square bracket opens a tag: an address carrying one
	 * would take the rest of the report with it.
	 */
	private function normalizeAddress(string $address): string
	{
		$address = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $address) ?? '';
		$address = str_replace(['[', ']'], ['(', ')'], $address);

		return mb_substr(trim(preg_replace('/\s+/u', ' ', $address) ?? ''), 0, self::ADDRESS_MAX_LENGTH);
	}

	/**
	 * Anything shorter than a minute is not a length of a visit but the moment of passing by, and a
	 * rounded "0 мин" beside it would read as a measurement. A phrase that never arrived is not a length
	 * either: kept, it would put an empty pair of brackets beside the address of the point.
	 */
	private function formatDuration(mixed $durationSec): string
	{
		if ($durationSec === null)
		{
			return '';
		}

		$seconds = (int)$durationSec;
		if ($seconds < self::SECONDS_IN_MINUTE)
		{
			return '';
		}

		$hours = intdiv($seconds, self::SECONDS_IN_HOUR);
		$minutes = intdiv($seconds % self::SECONDS_IN_HOUR, self::SECONDS_IN_MINUTE);

		$parts = [];
		if ($hours > 0)
		{
			$parts[] = Loc::getMessage('BPGCIA_DURATION_HOURS', ['#COUNT#' => $hours]) ?? '';
		}
		if ($minutes > 0 || $hours === 0)
		{
			$parts[] = Loc::getMessage('BPGCIA_DURATION_MINUTES', ['#COUNT#' => $minutes]) ?? '';
		}

		return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
	}

	private function getLimit(): int
	{
		return min(max(0, (int)$this->{self::CHECK_IN_LIMIT}), self::LIMIT_MAX);
	}

	private function setEmptyResult(): void
	{
		$this->setProperty(self::RETURN_COUNT, 0);
		$this->setProperty(self::RETURN_DETAILS_BB_LIST, '');
		$this->setProperty(self::RETURN_BLOCK_ITEMS_JSON, self::EMPTY_BLOCK_ITEMS_JSON);
		$this->setProperty(self::RETURN_TRUNCATED, false);
		$this->setProperty(self::RETURN_SUCCEEDED, false);
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			self::CHECK_IN_USER => [
				'Name' => Loc::getMessage('BPGCIA_PD_USER') ?? '',
				'FieldName' => self::CHECK_IN_USER,
				'Type' => FieldType::USER,
				'Required' => true,
			],
			self::CHECK_IN_FROM => [
				'Name' => Loc::getMessage('BPGCIA_PD_FROM') ?? '',
				'FieldName' => self::CHECK_IN_FROM,
				'Type' => FieldType::DATETIME,
				'Required' => true,
			],
			self::CHECK_IN_TO => [
				'Name' => Loc::getMessage('BPGCIA_PD_TO') ?? '',
				'FieldName' => self::CHECK_IN_TO,
				'Type' => FieldType::DATETIME,
				'Required' => true,
			],
			self::CHECK_IN_LIMIT => [
				'Name' => Loc::getMessage('BPGCIA_PD_LIMIT') ?? '',
				'FieldName' => self::CHECK_IN_LIMIT,
				'Type' => FieldType::INT,
			],
		];
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return static::getPropertiesMap([]);
	}

	/**
	 * The node reads where a named employee has been, and the template asking for it names whoever its
	 * author wants: the catalog of the designer offers the node to everyone allowed to author a template,
	 * and the runtime checks no rights of its own. So authoring it is kept to the administrator of the
	 * portal, the way the report node of `timeman` beside it is.
	 */
	public static function validateProperties($testProperties = [], ?CBPWorkflowTemplateUser $user = null)
	{
		$errors = [];

		if (!static::checkAdminPermissions())
		{
			$errors[] = [
				'code' => 'AccessDenied',
				'parameter' => 'Admin',
				'message' => Loc::getMessage('BPGCIA_ERROR_ACCESS_DENIED') ?? '',
			];
		}

		return array_merge($errors, parent::validateProperties($testProperties, $user));
	}

	private static function checkAdminPermissions(): bool
	{
		return (new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->isAdmin();
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}
}
