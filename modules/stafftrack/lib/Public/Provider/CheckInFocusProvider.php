<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Im\CheckInMessageProof;
use Bitrix\StaffTrack\Internal\Repository\CheckInRepository;
use Bitrix\StaffTrack\Public\Services\EmployeeRouteAccessService;
use Bitrix\StaffTrack\Public\Services\PointAcceptanceService;

class CheckInFocusProvider
{
	private const DAY_FORMAT = 'Y-m-d';
	private const DATE_CREATE_FORMAT = 'Y-m-d H:i:s';

	private EmployeeRouteAccessService $access;
	private CheckInMessageProof $proof;

	public function __construct(?EmployeeRouteAccessService $access = null, ?CheckInMessageProof $proof = null)
	{
		$this->access = $access ?? new EmployeeRouteAccessService();
		$this->proof = $proof ?? new CheckInMessageProof();
	}

	public function resolve(
		int $viewerId,
		int $employeeId,
		int $checkInId,
		int $messageId = 0,
		string $blockId = '',
	): ?CheckInFocus
	{
		if ($viewerId <= 0 || $employeeId <= 0 || $checkInId <= 0)
		{
			return null;
		}

		if (!$this->access->isIntranetUser($viewerId) || !$this->access->isActiveEmployee($employeeId))
		{
			return null;
		}

		$row = $this->readCheckIn($checkInId) ?? $this->readFoldedCheckIn($viewerId, $checkInId, $messageId);

		return $this->resolveRow($viewerId, $employeeId, $checkInId, $row, $messageId, $blockId);
	}

	public function resolveByCheckIn(
		int $viewerId,
		int $checkInId,
		int $messageId = 0,
		string $blockId = '',
	): ?CheckInFocus
	{
		if ($viewerId <= 0 || $checkInId <= 0 || !$this->access->isIntranetUser($viewerId))
		{
			return null;
		}

		$row = $this->readCheckIn($checkInId) ?? $this->readFoldedCheckIn($viewerId, $checkInId, $messageId);
		$employeeId = (int)($row['USER_ID'] ?? 0);
		if ($employeeId <= 0 || !$this->access->isActiveEmployee($employeeId))
		{
			return null;
		}

		return $this->resolveRow($viewerId, $employeeId, $checkInId, $row, $messageId, $blockId);
	}

	protected function getServerNow(): int
	{
		return time();
	}

	protected function readCheckIn(int $checkInId): ?array
	{
		return (new CheckInRepository())->getCheckInsByIds([$checkInId])[0] ?? null;
	}

	protected function readAggregatedCheckIn(int $userId, int $checkInId, int $notAfterTimestamp): ?array
	{
		return (new CheckInRepository())->findAggregatedCheckIn($userId, $checkInId, $notAfterTimestamp);
	}

	private function readFoldedCheckIn(int $viewerId, int $checkInId, int $messageId): ?array
	{
		if ($messageId <= 0)
		{
			return null;
		}

		$origin = $this->proof->originOf($viewerId, $messageId);
		if ($origin === null)
		{
			return null;
		}

		return $this->readAggregatedCheckIn(
			$origin['authorId'],
			$checkInId,
			$origin['timestamp'] + PointAcceptanceService::FUTURE_CLOCK_TOLERANCE_SEC,
		);
	}

	private function resolveRow(
		int $viewerId,
		int $employeeId,
		int $checkInId,
		?array $row,
		int $messageId,
		string $blockId,
	): ?CheckInFocus
	{
		if (
			$row === null
			|| (int)($row['USER_ID'] ?? 0) !== $employeeId
			|| !CheckInNormalizer::hasGeo($row)
		)
		{
			return null;
		}

		if ($viewerId === $employeeId || $this->access->isAccessibleEmployee($viewerId, $employeeId))
		{
			return $this->buildFocus($row, $checkInId, $employeeId, CheckInFocusScope::Route);
		}

		$messageIds = is_array($row['MESSAGE_IDS'] ?? null) ? $row['MESSAGE_IDS'] : [];
		if (!$this->proof->proves($viewerId, $employeeId, $checkInId, $messageIds, $messageId, $blockId))
		{
			return null;
		}

		return $this->buildFocus($row, $checkInId, $employeeId, CheckInFocusScope::Point);
	}

	private function buildFocus(
		array $row,
		int $checkInId,
		int $employeeId,
		CheckInFocusScope $scope,
	): CheckInFocus
	{
		$timestamp = self::extractTimestamp($row['DATE_CREATE'] ?? null);
		$timezoneOffset = isset($row['USER_TIMEZONE'])
			? (int)$row['USER_TIMEZONE']
			: $this->access->getTimezoneOffset($employeeId)
		;

		return new CheckInFocus(
			checkInId: $checkInId,
			employeeId: $employeeId,
			lat: (float)$row['LATITUDE'],
			lon: (float)$row['LONGITUDE'],
			address: (string)($row['ADDRESS'] ?? ''),
			timestamp: $timestamp,
			timezoneOffset: $timezoneOffset,
			dateCreate: date(self::DATE_CREATE_FORMAT, $timestamp + $timezoneOffset),
			isToday: date(self::DAY_FORMAT, $timestamp + $timezoneOffset)
				=== date(self::DAY_FORMAT, $this->getServerNow() + $timezoneOffset),
			scope: $scope,
			description: Emoji::decode((string)($row['DESCRIPTION'] ?? '')),
		);
	}

	private static function extractTimestamp(mixed $value): int
	{
		if ($value instanceof DateTime)
		{
			return $value->getTimestamp();
		}

		return is_int($value) ? $value : 0;
	}
}
