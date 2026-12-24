<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller;

use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\OfficeUnavailableFilter;
use Bitrix\StaffTrack\Internal\Integration\Im\CheckInMessageFiles;
use Bitrix\StaffTrack\Internal\Integration\Pull\Tag;
use Bitrix\StaffTrack\Internal\Service\CheckIn\RouteWebPayload;
use Bitrix\StaffTrack\Item\User;
use Bitrix\StaffTrack\Provider\UserProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInFocus;
use Bitrix\StaffTrack\Public\Provider\CheckInFocusProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInFocusScope;
use Bitrix\StaffTrack\Public\Provider\CheckInProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInSectionUrlProvider;
use Bitrix\StaffTrack\Public\Provider\GeoProvider;
use Bitrix\StaffTrack\Public\Services\DayAddressQueue;
use Bitrix\StaffTrack\Public\Services\EmployeeRouteAccessService;
use Bitrix\StaffTrack\Public\Services\PointSnapshot;

class CheckInRoute extends Controller
{
	protected const ACCESS_DENIED = 'STAFFTRACK_ROUTE_ACCESS_DENIED';
	private const BLOCK_ID_MAX_LENGTH = 255;
	private const DAY_FORMAT = 'Y-m-d';

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new OfficeUnavailableFilter(),
		];
	}

	public function configureActions(): array
	{
		return [
			'get' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
			'getLastPointSnapshot' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
			'getPointAddress' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
			'getCheckInPoint' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getAction(
		int $employeeId,
		int $checkInId = 0,
		int $messageId = 0,
		string $blockId = '',
		string $date = '',
	): ?array
	{
		$viewerId = (int)CurrentUser::get()->getId();
		if ($checkInId > 0)
		{
			return $this->getFocusedDay($viewerId, $employeeId, $checkInId, $messageId, $blockId);
		}

		if (!$this->canViewRoute($viewerId, $employeeId))
		{
			$this->addError(new Error('Access denied', self::ACCESS_DENIED));

			return null;
		}

		$timezoneOffset = $this->getTimezoneOffset($employeeId);
		$serverNow = $this->getServerNow();
		$dayTimestamp = $this->resolveDayTimestamp($date, $serverNow, $timezoneOffset);

		$day = $this->getCheckInProvider()->getUserCheckInByDate(
			$employeeId,
			$dayTimestamp,
			$timezoneOffset,
			withFlatList: false,
		);

		$this->getDayAddressQueue()->enqueue($day, $employeeId, $viewerId);

		return RouteWebPayload::format(
			$day,
			$this->getEmployee($employeeId),
			Tag::getUserTag($viewerId),
			isToday: $dayTimestamp === $serverNow,
		);
	}

	private function resolveDayTimestamp(string $date, int $serverNow, int $timezoneOffset): int
	{
		if (!CheckInSectionUrlProvider::isDate($date))
		{
			return $serverNow;
		}

		$today = date(self::DAY_FORMAT, $serverNow + $timezoneOffset);
		if ($date >= $today)
		{
			return $serverNow;
		}

		[$year, $month, $dayOfMonth] = array_map('intval', explode('-', $date));

		return mktime(12, 0, 0, $month, $dayOfMonth, $year) - $timezoneOffset;
	}

	protected function getServerNow(): int
	{
		return time();
	}

	/**
	 * @return array{
	 *     checkInId: int,
	 *     lat: float,
	 *     lon: float,
	 *     address: string,
	 *     time: int,
	 *     dateCreate: string,
	 *     employee: array{id: int, name: string, workPosition: string, avatar: string},
	 *     scope: string,
	 *     isToday: bool,
	 *     description?: string,
	 *     files?: list<array<string, mixed>>,
	 * }|null
	 */
	public function getCheckInPointAction(
		int $employeeId,
		int $checkInId,
		int $messageId = 0,
		string $blockId = '',
	): ?array
	{
		$viewerId = (int)CurrentUser::get()->getId();
		$focus = $employeeId > 0
			? $this->resolveFocus($viewerId, $employeeId, $checkInId, $messageId, $blockId)
			: $this->resolveFocusByCheckIn($viewerId, $checkInId, $messageId, $blockId)
		;
		if ($focus === null)
		{
			$this->addError(new Error('Access denied', self::ACCESS_DENIED));

			return null;
		}

		$employee = $this->getEmployee($focus->employeeId);

		$point = [
			'checkInId' => $focus->checkInId,
			'lat' => $focus->lat,
			'lon' => $focus->lon,
			'address' => $focus->address,
			'time' => $focus->timestamp,
			'dateCreate' => $focus->dateCreate,
			'employee' => [
				'id' => (int)$employee['id'],
				'name' => (string)$employee['name'],
				'workPosition' => (string)$employee['workPosition'],
				'avatar' => (string)$employee['avatar'],
			],
			'scope' => $focus->scope->value,
			'isToday' => $focus->isToday,
		];

		if ($focus->scope !== CheckInFocusScope::Point)
		{
			return $point;
		}

		return [
			...$point,
			'description' => $focus->description,
			'files' => $this->getMessageFiles()->readableOf($messageId, $viewerId),
		];
	}

	/**
	 * @return array{snapshotUrl: string|null}|null
	 */
	public function getLastPointSnapshotAction(int $employeeId): ?array
	{
		$viewerId = (int)CurrentUser::get()->getId();
		if (!$this->canViewRoute($viewerId, $employeeId))
		{
			$this->addError(new Error('Access denied', self::ACCESS_DENIED));

			return null;
		}

		$point = $this->getCheckInProvider()->getLatestDayPoint(
			$employeeId,
			$this->getTimezoneOffset($employeeId),
		);

		if ($point === null)
		{
			return ['snapshotUrl' => null];
		}

		return [
			'snapshotUrl' => $this->getPointSnapshot()->renderUrl((float)$point['lat'], (float)$point['lon']),
		];
	}

	/**
	 * @return array{address: string|null}|null
	 */
	public function getPointAddressAction(int $employeeId, int $checkInId): ?array
	{
		$viewerId = (int)CurrentUser::get()->getId();
		if (!$this->canViewRoute($viewerId, $employeeId))
		{
			$this->addError(new Error('Access denied', self::ACCESS_DENIED));

			return null;
		}

		$point = $this->getCheckInProvider()->getPointOfUser(
			$employeeId,
			$checkInId,
			$this->getTimezoneOffset($employeeId),
		);

		if ($point === null)
		{
			return ['address' => null];
		}

		$address = trim((string)($point['address'] ?? ''));
		if ($address === '')
		{
			$address = trim($this->resolvePointAddress((float)$point['lat'], (float)$point['lon']));
		}

		return ['address' => $address === '' ? null : $address];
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

	/**
	 * @return array<string, mixed>|null
	 */
	private function getFocusedDay(
		int $viewerId,
		int $employeeId,
		int $checkInId,
		int $messageId,
		string $blockId,
	): ?array
	{
		$focus = $this->resolveFocus($viewerId, $employeeId, $checkInId, $messageId, $blockId);
		if ($focus === null)
		{
			$this->addError(new Error('Access denied', self::ACCESS_DENIED));

			return null;
		}

		$employee = $this->getEmployee($focus->employeeId);

		if ($focus->scope === CheckInFocusScope::Point)
		{
			return RouteWebPayload::formatPoint(
				$employee,
				$this->getMessageFiles()->readableOf($messageId, $viewerId),
				$focus,
			);
		}

		$day = $this->getCheckInProvider()->getUserCheckInByDate(
			$focus->employeeId,
			$focus->timestamp,
			$focus->timezoneOffset,
			withFlatList: false,
		);

		$focusPayload = [
			'checkInId' => $focus->checkInId,
			'markerId' => $focus->findMarkerId($day['markers'] ?? []),
			'isToday' => $focus->isToday,
		];

		$this->getDayAddressQueue()->enqueue($day, $focus->employeeId, $viewerId);

		return [
			...RouteWebPayload::format($day, $employee, Tag::getUserTag($viewerId), $focusPayload, $focus->isToday),
			'scope' => $focus->scope->value,
		];
	}

	private function resolveFocus(
		int $viewerId,
		int $employeeId,
		int $checkInId,
		int $messageId,
		string $blockId,
	): ?CheckInFocus
	{
		if (mb_strlen($blockId) > self::BLOCK_ID_MAX_LENGTH)
		{
			return null;
		}

		return $this->getFocusProvider()->resolve($viewerId, $employeeId, $checkInId, $messageId, $blockId);
	}

	private function resolveFocusByCheckIn(
		int $viewerId,
		int $checkInId,
		int $messageId,
		string $blockId,
	): ?CheckInFocus
	{
		if (mb_strlen($blockId) > self::BLOCK_ID_MAX_LENGTH)
		{
			return null;
		}

		return $this->getFocusProvider()->resolveByCheckIn($viewerId, $checkInId, $messageId, $blockId);
	}

	protected function canViewRoute(int $viewerId, int $employeeId): bool
	{
		return $employeeId > 0
			&& $this->isIntranetUser($viewerId)
			&& $this->isActiveEmployee($employeeId)
			&& ($employeeId === $viewerId || $this->isAccessibleEmployee($viewerId, $employeeId))
		;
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

	/**
	 * @return array{id: int, name: string, workPosition: string, avatar: string}
	 */
	protected function getEmployee(int $employeeId): array
	{
		$users = UserProvider::getInstance()->getUsers([$employeeId])->getValues();
		$user = $users[0] ?? null;

		if (!$user instanceof User)
		{
			return ['id' => $employeeId, 'name' => '', 'workPosition' => '', 'avatar' => ''];
		}

		return [
			'id' => $user->id,
			'name' => $user->name,
			'workPosition' => $user->workPosition,
			'avatar' => $user->avatar,
		];
	}

	protected function getFocusProvider(): CheckInFocusProvider
	{
		return new CheckInFocusProvider($this->getRouteAccessService());
	}

	protected function getMessageFiles(): CheckInMessageFiles
	{
		return new CheckInMessageFiles();
	}

	protected function getCheckInProvider(): CheckInProvider
	{
		return new CheckInProvider();
	}

	protected function getDayAddressQueue(): DayAddressQueue
	{
		return new DayAddressQueue();
	}

	protected function getPointSnapshot(): PointSnapshot
	{
		return new PointSnapshot();
	}
}
