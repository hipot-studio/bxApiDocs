<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Dictionary\EmployeeOfficeCardStatus;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Item\EmployeeLocationBlock;
use Bitrix\StaffTrack\Item\EmployeeOfficeCard;
use Bitrix\StaffTrack\Item\EmployeeProfileBlock;
use Bitrix\StaffTrack\Provider\UserProvider;
use Bitrix\StaffTrack\Public\Services\EmployeeRouteAccessService;
use Bitrix\StaffTrack\Public\Services\PointSnapshot;

class EmployeeLocationBlockProvider
{
	private const MAP_PAGE_PATH = 'stafftrack/offices/';

	/** @var array<string, bool> */
	private array $routeAvailabilityCache = [];

	/** @var array<int, int> */
	private array $timezoneOffsetCache = [];

	public function getBlock(int $viewerId, int $employeeId, bool $allowSnapshotRender = false): ?EmployeeLocationBlock
	{
		if (!$this->areOfficesAvailable())
		{
			return null;
		}

		[$block] = $this->resolveBlock($viewerId, $employeeId, $allowSnapshotRender, false);

		return $block;
	}

	public function getProfileBlock(
		int $viewerId,
		int $employeeId,
		bool $allowSnapshotRender = false,
	): EmployeeProfileBlock
	{
		if (!$this->areOfficesAvailable())
		{
			return EmployeeProfileBlock::none();
		}

		[$block, $card] = $this->resolveBlock($viewerId, $employeeId, $allowSnapshotRender, true);
		$currentOfficeCard = $card?->status === EmployeeOfficeCardStatus::AVAILABLE ? $card : null;

		return new EmployeeProfileBlock(
			$block,
			$card !== null && $card->canAssign,
			$currentOfficeCard?->officeId,
			$currentOfficeCard?->title,
		);
	}

	/**
	 * @return array{?EmployeeLocationBlock, ?EmployeeOfficeCard}
	 */
	private function resolveBlock(
		int $viewerId,
		int $employeeId,
		bool $allowSnapshotRender,
		bool $isCardNeededOnRoute,
	): array
	{
		if ($this->hasDayCheckInOfEmployee($employeeId) && $this->isLocationAvailable($viewerId, $employeeId))
		{
			$point = $this->getLatestDayPointOfEmployee($employeeId);
			if ($point !== null)
			{
				return [
					$this->makeRouteBlock(
						$employeeId,
						$point,
						$allowSnapshotRender,
						$this->getRouteUrl($employeeId, $this->getPointDate($point)),
					),
					$isCardNeededOnRoute ? $this->getOfficeCard($viewerId, $employeeId, false) : null,
				];
			}
		}

		$card = $this->getOfficeCard($viewerId, $employeeId, $allowSnapshotRender);
		if ($card->status !== EmployeeOfficeCardStatus::AVAILABLE || $card->officeId === null)
		{
			return [null, $card];
		}

		$isRouteAvailable = $this->isRouteAvailable($viewerId, $employeeId);
		$mapUrl = $isRouteAvailable ? $this->getRouteUrl($employeeId) : null;

		return [
			EmployeeLocationBlock::office(
				$card->officeId,
				$card->title,
				$card->address,
				$card->snapshotUrl,
				$isRouteAvailable,
				$mapUrl ?? $this->getOfficeUrl($card->officeId),
				$card->presence,
			),
			$card,
		];
	}

	public function hasBlock(int $viewerId, int $employeeId): bool
	{
		if (!$this->areOfficesAvailable())
		{
			return $this->isOfficesTariffLocked() && $viewerId > 0 && $this->isIntranetUser($viewerId);
		}

		if (
			$this->getWorkingOfficeId($employeeId) !== null
			&& $this->canViewOfficeCard($viewerId, $employeeId)
		)
		{
			return true;
		}

		return $this->hasDayCheckInOfEmployee($employeeId)
			&& $this->isLocationAvailable($viewerId, $employeeId)
			&& $this->getLatestDayPointOfEmployee($employeeId) !== null
		;
	}

	private function hasDayCheckInOfEmployee(int $employeeId): bool
	{
		return $this->hasDayCheckIn($employeeId, $this->getTimezoneOffsetOfEmployee($employeeId));
	}

	private function getLatestDayPointOfEmployee(int $employeeId): ?array
	{
		return $this->getLatestDayPoint($employeeId, $this->getTimezoneOffsetOfEmployee($employeeId));
	}

	private function getTimezoneOffsetOfEmployee(int $employeeId): int
	{
		return $this->timezoneOffsetCache[$employeeId] ??= $this->getTimezoneOffset($employeeId);
	}

	private function makeRouteBlock(
		int $employeeId,
		array $point,
		bool $allowSnapshotRender,
		string $mapUrl,
	): EmployeeLocationBlock
	{
		$latitude = (float)$point['lat'];
		$longitude = (float)$point['lon'];
		$address = trim((string)($point['address'] ?? ''));
		if ($address === '' && $allowSnapshotRender)
		{
			$address = trim($this->resolvePointAddress($latitude, $longitude));
		}
		$time = (int)$point['time'];
		$dateCreate = (string)($point['dateCreate'] ?? '');

		return EmployeeLocationBlock::route(
			$address === '' ? null : $address,
			$time,
			$dateCreate === '' ? null : $dateCreate,
			CheckInNormalizer::zoneOffsetFromDateCreate($time, $dateCreate),
			$allowSnapshotRender
				? $this->renderPointSnapshotUrl($latitude, $longitude)
				: $this->getStoredPointSnapshotUrl($latitude, $longitude),
			$mapUrl,
			$this->getEmployeeAvatarUrl($employeeId),
			(int)$point['id'],
		);
	}

	private function isLocationAvailable(int $viewerId, int $employeeId): bool
	{
		return $this->isOwnLocationAvailable($viewerId, $employeeId)
			|| $this->isRouteAvailable($viewerId, $employeeId)
		;
	}

	private function isOwnLocationAvailable(int $viewerId, int $employeeId): bool
	{
		return $viewerId > 0
			&& $viewerId === $employeeId
			&& $this->isIntranetUser($viewerId)
			&& $this->isActiveEmployee($employeeId)
		;
	}

	protected function isRouteAvailable(int $viewerId, int $employeeId): bool
	{
		return $this->routeAvailabilityCache[$viewerId . ':' . $employeeId]
			??= $this->resolveRouteAvailability($viewerId, $employeeId);
	}

	private function resolveRouteAvailability(int $viewerId, int $employeeId): bool
	{
		if ($viewerId <= 0 || $employeeId <= 0 || $viewerId === $employeeId)
		{
			return false;
		}

		if (!$this->isIntranetUser($viewerId))
		{
			return false;
		}

		if (!$this->isActiveEmployee($employeeId))
		{
			return false;
		}

		return $this->isAccessibleEmployee($viewerId, $employeeId);
	}

	protected function areOfficesAvailable(): bool
	{
		return $this->getOfficesAvailability()->isAccessible();
	}

	protected function isOfficesTariffLocked(): bool
	{
		return $this->getOfficesAvailability()->isTariffLocked();
	}

	protected function getOfficesAvailability(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	protected function isIntranetUser(int $userId): bool
	{
		return $this->getRouteAccessService()->isIntranetUser($userId);
	}

	protected function isActiveEmployee(int $employeeId): bool
	{
		return $this->getRouteAccessService()->isActiveEmployee($employeeId);
	}

	protected function isAccessibleEmployee(int $viewerId, int $employeeId): bool
	{
		return $this->getRouteAccessService()->isAccessibleEmployee($viewerId, $employeeId);
	}

	protected function getTimezoneOffset(int $employeeId): int
	{
		return $this->getRouteAccessService()->getTimezoneOffset($employeeId);
	}

	protected function getRouteAccessService(): EmployeeRouteAccessService
	{
		return new EmployeeRouteAccessService();
	}

	protected function hasDayCheckIn(int $employeeId, int $timezoneOffset): bool
	{
		return (new CheckInProvider())->hasDayCheckIn($employeeId, $timezoneOffset);
	}

	protected function getLatestDayPoint(int $employeeId, int $timezoneOffset): ?array
	{
		return (new CheckInProvider())->getLatestDayPoint($employeeId, $timezoneOffset, withStatsBackFill: false);
	}

	protected function getOfficeCard(int $viewerId, int $employeeId, bool $allowSnapshotRender): EmployeeOfficeCard
	{
		return (new EmployeeOfficeProvider())->getProfileCard($viewerId, $employeeId, $allowSnapshotRender);
	}

	protected function canViewOfficeCard(int $viewerId, int $employeeId): bool
	{
		return (new EmployeeOfficeProvider())->canViewEmployee($viewerId, $employeeId);
	}

	protected function getStoredPointSnapshotUrl(float $lat, float $lon): ?string
	{
		return (new PointSnapshot())->getStoredUrl($lat, $lon);
	}

	protected function renderPointSnapshotUrl(float $lat, float $lon): ?string
	{
		return (new PointSnapshot())->renderUrl($lat, $lon);
	}

	protected function resolvePointAddress(float $lat, float $lon): string
	{
		try
		{
			$result = (new GeoProvider($lat, $lon))->getAddress();
		}
		catch (\Throwable)
		{
			return '';
		}

		return $result->isSuccess() ? (string)($result->getData()['address'] ?? '') : '';
	}

	protected function getEmployeeAvatarUrl(int $employeeId): ?string
	{
		$user = UserProvider::getInstance()->getUsers([$employeeId])->getValues()[0] ?? null;
		$avatarUrl = $user->avatar ?? '';

		return $avatarUrl === '' ? null : $avatarUrl;
	}

	protected function getWorkingOfficeId(int $employeeId): ?int
	{
		if ($employeeId <= 0)
		{
			return null;
		}

		return (new OfficeEmployeeRepository())->getWorkingOfficeIdByUserId($employeeId);
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}

	private function getRouteUrl(int $employeeId, ?string $date = null): string
	{
		return (new CheckInSectionUrlProvider($this->getSiteDir()))->getEmployeeDayUrl($employeeId, $date);
	}

	private function getPointDate(array $point): ?string
	{
		$date = substr((string)($point['dateCreate'] ?? ''), 0, 10);

		return CheckInSectionUrlProvider::isDate($date) ? $date : null;
	}

	private function getOfficeUrl(int $officeId): string
	{
		return $this->getSiteDir() . self::MAP_PAGE_PATH . '?office_id=' . $officeId;
	}
}
