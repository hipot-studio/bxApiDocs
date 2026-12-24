<?php

namespace Bitrix\StaffTrackMobile\Infrastructure\Controllers;

use Bitrix\Main\Application;
use Bitrix\Main\Config;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Mobile\Provider\UserRepository;
use Bitrix\Mobile\Tourist;
use Bitrix\StaffTrack\Controller\Trait\ErrorResponseTrait;
use Bitrix\StaffTrack\Dictionary\CheckInGeoPermissionState;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Public\Command\CheckIn\AddBatch;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Command\Office\ConfirmPresence;
use Bitrix\StaffTrack\Public\Provider\ChatProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInFormProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInGeoPermissionProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorVisitProvider;
use Bitrix\StaffTrack\Public\Provider\DepartmentProvider;
use Bitrix\StaffTrack\Public\Provider\GeoProvider;
use Bitrix\StaffTrack\Public\Services\AddressResolverService;
use Bitrix\StaffTrack\Public\Services\CheckInService;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\Attribute\CheckInToolEnabled;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\CheckInAvailableByRegionFilter;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\IntranetOnlyFilter;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\NewCheckInEnabledFilter;
use Bitrix\StaffTrackMobile\Infrastructure\Controllers\CheckIn\Deliveries;
use Bitrix\StaffTrackMobile\Public\Features\CheckInV3StaffSelectorFeature;
use Bitrix\StaffTrackMobile\Public\Features\PresenceListFeature;

final class CheckIn extends Base
{
	use ErrorResponseTrait;

	/**
	 * Every spelling a client can refuse the flat list in. The payload of an action travels as a query
	 * string, so a boolean of the client reaches the server as the text `false`, and a `bool` parameter
	 * of the action would read that as consent - the refusal is taken as text instead.
	 */
	private const FLAT_LIST_REFUSALS = ['', '0', 'n', 'false'];
	private const GEO_PERMISSION_GRANTED_EVENT = 'stafftrack_check_in_v2_location_permission_granted';

	public function configureActions(): array
	{
		return [];
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IntranetOnlyFilter(),
			new NewCheckInEnabledFilter(),
			new CheckInAvailableByRegionFilter(),
			new CloseSession(),
		];
	}

	/**
	 * @throws BinderArgumentException
	 */
	public function getAutoWiredParameters(): array
	{
		return [
			new ExactParameter(
				CheckInDto::class,
				'checkInDto',
				function($className, $checkInDto) {
					return CheckInDto::createFromArray((array)$checkInDto);
				},
			),
		];
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.add
	 * @param CheckInDto $checkInDto
	 * @return array|null
	 */
	#[CheckInToolEnabled]
	public function addAction(CheckInDto $checkInDto, array $uploadedFiles = []): ?array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		$checkInDto->setUserId($userId);

		$timeZone = \CTimeZone::GetOffset();
		$checkInDto->setUserTimezone($timeZone);

		$result = CheckInService::getInstance()->add($checkInDto, $uploadedFiles);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.batchAdd
	 * @param array $checkIns
	 * @return array|null
	 */
	#[CheckInToolEnabled]
	public function batchAddAction(array $checkIns): ?array
	{
		// The authoritative bound lives in the command, but it is applied once the whole request has been
		// turned into DTOs. Here it costs O(1) and spares the worker an object per element of a request
		// that will be refused anyway. The answer carries the code of the command: whichever of the two
		// bounds fires, the client sees one outcome, and an answer without a code it would repeat as a
		// network failure forever.
		if (count($checkIns) > CheckInService::MAX_BATCH_SIZE)
		{
			$this->addErrors([
				new \Bitrix\Main\Error(
					'Check-in batch size exceeds the limit of ' . CheckInService::MAX_BATCH_SIZE,
					AddBatch::ERROR_BATCH_SIZE,
				),
			]);

			return null;
		}

		$userId = (int)$this->getCurrentUser()?->getId();
		$timeZone = \CTimeZone::GetOffset();

		$dtos = [];
		foreach ($checkIns as $point)
		{
			$dto = CheckInDto::createFromArray((array)$point);
			$dto->setUserId($userId);
			$dto->setUserTimezone($timeZone);

			$dtos[] = $dto;
		}

		$result = CheckInService::getInstance()->addBatch($dtos);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.createChatWithDepartmentHead
	 * @return array
	 */
	public function createChatWithDepartmentHeadAction(): array
	{
		$chatCreateResult = (new ChatProvider())->createDepartmentHeadChat();

		if (!$chatCreateResult->isSuccess())
		{
			$this->addErrors($chatCreateResult->getErrors());

			return [];
		}

		return $chatCreateResult->getData();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.createOfficesTariffAdminChat
	 * @return array|null
	 */
	public function createOfficesTariffAdminChatAction(): ?array
	{
		$chatProvider = new ChatProvider();
		// @phpstan-ignore function.alreadyNarrowedType (an older stafftrack has no such method)
		if (!method_exists($chatProvider, 'createOfficesTariffAdminChat'))
		{
			$this->addError(new \Bitrix\Main\Error('Offices tariff chat is not supported'));

			return null;
		}

		$userId = (int)$this->getCurrentUser()?->getId();
		$chatCreateResult = $chatProvider->createOfficesTariffAdminChat($userId);
		if (!$chatCreateResult->isSuccess())
		{
			$this->addErrors($chatCreateResult->getErrors());

			return null;
		}

		return $chatCreateResult->getData();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.getUserCheckInByDate
	 * @param int $userId
	 * @param int $timestamp
	 * @param string $withFlatList a bundle that reads only `markers` and `track` refuses the flat list
	 * @return array
	 */
	#[CheckInToolEnabled]
	public function getUserCheckInByDateAction(int $userId, int $timestamp, string $withFlatList = 'Y'): ?array
	{
		if (!$this->canViewEmployee($userId))
		{
			return null;
		}

		$timezoneOffset = \CTimeZone::GetOffset();
		$result = (new CheckInProvider())->getUserCheckInByDate(
			$userId,
			$timestamp,
			$timezoneOffset,
			self::wantsFlatList($withFlatList),
		);
		$result['users'] = UserRepository::getByIds([$userId]);
		$isDayLive = ($result['isDayLive'] ?? false) === true;
		$geoPermission = $isDayLive ? new CheckInGeoPermissionProvider() : null;
		$result['isGeoPermissionPostponed'] = $geoPermission?->isPostponementInForce($userId) ?? false;
		// A non-postponed permission can also mean auto check-ins are disabled for the department.
		$result['canResolveStandalonePositionAddress'] = $geoPermission !== null
			&& ($result['isDayClosed'] ?? true) === false
			&& $userId === (int)$this->getCurrentUser()?->getId()
			&& self::hasConfirmedGeoPermission($geoPermission, $userId);

		$this->addExecutorVisitLinks($result, $userId);
		$this->enqueueTimelineAddressResolve($result, $userId);

		return $result;
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.getMapData
	 * @param int $timestamp
	 * @param array $entities
	 * @return array
	 */
	#[CheckInToolEnabled]
	public function getMapDataAction(int $timestamp = 0, array $entities = []): array
	{
		$provider = new CheckInProvider();
		$timezoneOffset = \CTimeZone::GetOffset();
		$userId = (int)$this->getCurrentUser()?->getId();
		$isStaffSelectorEnabled = (new CheckInV3StaffSelectorFeature())->isEnabled();
		$mapEntities = $isStaffSelectorEnabled ? $entities : [];

		[
			'checkIns' => $checkIns,
			'stats' => $stats,
			'manualStats' => $manualStats,
			'checkInRolloutEnabled' => $checkInRolloutEnabled,
			'subscribedUserIds' => $subscribedUserIds,
		] = $provider->getLatestUsersCheckInByDepartment(
			$timezoneOffset,
			$timestamp,
			$mapEntities,
		);

		return [
			'checkIns' => $checkIns,
			'stats' => $stats,
			'manualStats' => $manualStats,
			'checkInRolloutEnabled' => $checkInRolloutEnabled,
			'subscribedUserIds' => $subscribedUserIds,
			'hasSubordinates' => self::hasSubordinates($userId, $mapEntities, $subscribedUserIds),
			'users' => UserRepository::getByIds(array_column($checkIns, 'userId')),
			'isWesternPortal' => Feature::isGeoRetentionLimited(),
			'isGeoEncryptionAvailable' => Feature::isGeoEncryptionAvailable(),
			'isCheckInV3StaffSelectorEnabled' => $isStaffSelectorEnabled,
			// the gate of the presence widget over the map: the client is told of it here and nowhere else
			'isPresenceListEnabled' => Config\Feature::isEnabled(PresenceListFeature::class),
		];
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.getEmployeeRoute
	 * @param int $userId
	 * @param int $timestamp
	 * @param string $withFlatList a bundle that reads only `markers` and `track` refuses the flat list
	 * @param int $checkInId
	 * @return array
	 */
	#[CheckInToolEnabled]
	public function getEmployeeRouteAction(
		int $userId,
		int $timestamp,
		string $withFlatList = 'Y',
		int $checkInId = 0
	): ?array
	{
		if (!$this->canViewEmployee($userId))
		{
			return null;
		}

		$timezoneOffset = \CTimeZone::GetOffset();
		$result = (new CheckInProvider())->getEmployeeRoute(
			$userId,
			$timestamp,
			$timezoneOffset,
			self::wantsFlatList($withFlatList),
			$checkInId,
		);

		$this->enqueueTimelineAddressResolve($result, $userId);

		return $result;
	}

	/** @ajaxAction stafftrackmobile.v2.CheckIn.getExecutorCheckInMapUpdate */
	#[CheckInToolEnabled]
	public function getExecutorCheckInMapUpdateAction(int $checkInId): ?array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if (
			!$this->canViewEmployee($userId)
			// @phpstan-ignore function.alreadyNarrowedType (StaffTrack can be updated separately.)
			|| !method_exists(ExecutorVisitProvider::class, 'getCheckInMapUpdate')
		)
		{
			return null;
		}

		$update = (new ExecutorVisitProvider())->getCheckInMapUpdate($userId, $checkInId);
		if ($update !== null && $update['point']['address'] === '')
		{
			$this->enqueueTimelineAddressResolve(['markers' => [$update['point']]], $userId);
		}

		return $update;
	}

	private function addExecutorVisitLinks(array &$result, int $userId): void
	{
		if (
			$userId !== (int)$this->getCurrentUser()?->getId()
			// @phpstan-ignore function.alreadyNarrowedType (Both modules can be updated independently.)
			|| !method_exists(ExecutorVisitProvider::class, 'getCheckInLinks')
			|| !Deliveries::isAvailableFor($userId)
		)
		{
			return;
		}

		$ids = array_values(array_unique(array_filter(array_column($result['markers'], 'checkInId'))));
		$links = (new ExecutorVisitProvider())->getCheckInLinks($userId, $ids);
		foreach ($result['markers'] as &$marker)
		{
			$checkInId = $marker['checkInId'] ?? 0;
			if (isset($links[$checkInId]))
			{
				$marker['executorVisit'] = $links[$checkInId];
			}
		}
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.loadCheckInForm
	 * @param float $latitude
	 * @param float $longitude
	 * @param string $dialogId
	 * @return array|null
	 */
	public function loadCheckInFormAction(float $latitude = 0, float $longitude = 0, string $dialogId = ''): ?array
	{
		$userId = (int)$this->getCurrentUser()?->getId();

		$formProvider = new CheckInFormProvider();

		$needGeo = ($latitude !== 0.0 && $longitude !== 0.0);
		$requestedDialogId = $dialogId !== '' ? $dialogId : null;
		$result = $needGeo
			? $formProvider->load($userId, $latitude, $longitude, $requestedDialogId)
			: $formProvider->load($userId, dialogId: $requestedDialogId);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();
		$data['users'] = UserRepository::getByIds([$userId]);
		$data['executorVisitsAvailable'] = Deliveries::isAvailableFor($userId);

		return $data;
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.getManualCheckInCount
	 * @param int $userId the employee the check-ins are counted for; the viewer when none is named
	 * @param int $timestamp the day the check-ins are counted for; today when none is named
	 * @return array|null
	 */
	#[CheckInToolEnabled]
	public function getManualCheckInCountAction(int $userId = 0, int $timestamp = 0): ?array
	{
		$employeeId = $userId > 0 ? $userId : (int)$this->getCurrentUser()?->getId();
		if (!$this->canViewEmployee($employeeId))
		{
			return null;
		}

		$day = $timestamp > 0 ? $timestamp : time();
		$timezoneOffset = \CTimeZone::GetOffset();

		$count = (new CheckInProvider())
			->getManualCheckInCountByDate($employeeId, $day, $timezoneOffset)
		;

		return ['count' => $count];
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.getAddressByCoordinates
	 * @param float $latitude
	 * @param float $longitude
	 * @return array
	 */
	#[CheckInToolEnabled]
	public function getAddressByCoordinatesAction(float $latitude, float $longitude): array
	{
		$geoProvider = new GeoProvider($latitude, $longitude);
		$result = $geoProvider->getAddress();
		$address = $result->isSuccess() ? ($result->getData()['address'] ?? '') : '';

		return ['address' => $address];
	}

	/**
	 * The signal of a client standing still: the anchor of its stay and the moment of its clock, weighed
	 * as one more point of the employee and stored nowhere. It stands behind the same prefilters and the
	 * same attribute as the acceptance of points, and answers nothing: the client has nothing to do with
	 * the outcome, and every rule of the signal lives in the command.
	 *
	 * @ajaxAction stafftrackmobile.v2.CheckIn.confirmPresence
	 * @param float $latitude
	 * @param float $longitude
	 * @param int $timestamp
	 */
	#[CheckInToolEnabled]
	public function confirmPresenceAction(float $latitude, float $longitude, int $timestamp): void
	{
		$userId = (int)$this->getCurrentUser()?->getId();

		$result = (new ConfirmPresence($userId))->execute($latitude, $longitude, $timestamp);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
		}
	}

	private static function hasConfirmedGeoPermission(CheckInGeoPermissionProvider $provider, int $userId): bool
	{
		try
		{
			return $provider->getPermission($userId)?->state === CheckInGeoPermissionState::GRANTED
				|| is_array(Tourist::getEvents()[self::GEO_PERMISSION_GRANTED_EVENT] ?? null);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * The queue takes the markers of the day and the two ends of the route, whichever bundle asks: the
	 * current one, which refuses the flat list, or an older one still on the device, which gets it. A marker
	 * is a place the day stopped at, and the ends of the route stand on technical moving points, which never
	 * appear in `markers` - the track is the only path by which those two reach the queue. Points that
	 * already have an address are dropped by queueCheckIns().
	 *
	 * The flat list of the day is never queued, even when the answer carries it. An address cell is a geohash
	 * of about 38 by 19 metres, so a moving employee leaves a cell per point, and one reading of one day would
	 * charge the portal a call to the geo service for each of them - a thousand of them on a day of travel,
	 * against the few a day stops at. The geo service is shared by the whole portal, and this is a read anyone
	 * can repeat at will.
	 *
	 * @param array{markers?: array<int, array>, track?: array<int, array>} $dayResult
	 */
	private function enqueueTimelineAddressResolve(array $dayResult, int $userId): void
	{
		if (!Feature::isGeoEncryptionAvailable())
		{
			return;
		}

		// the provider answers without markers or track when it has no viewer (CheckInProvider::getUserCheckInByDate)
		$points = array_merge(
			$dayResult['markers'] ?? [],
			self::collectRouteEnds($dayResult['track'] ?? [], $userId),
		);
		if (empty($points))
		{
			return;
		}

		$viewerId = (int)$this->getCurrentUser()?->getId();
		$resolver = new AddressResolverService();

		// the queue is filled before the answer leaves: a background job of this hit may never run,
		// and then the points would never reach the queue at all
		$resolver->queueCheckIns($points, $viewerId);

		// the resolving itself costs seconds of geo service calls, so it stays behind the answer, and it
		// runs even when the queue took nothing new: a repeat of the same day queues nothing, yet the
		// points of the earlier hit may still be waiting. A pass with nothing to do costs one attempt at
		// the lock, a skipped one costs the addresses of the day for good
		Application::getInstance()->addBackgroundJob(
			static fn() => $resolver->resolveQueued(),
		);
	}

	/**
	 * @param array<int, array> $track
	 * @return array<int, array>
	 */
	private static function collectRouteEnds(array $track, int $userId): array
	{
		if (empty($track))
		{
			return [];
		}

		$ends = [$track[array_key_first($track)]];
		if (count($track) > 1)
		{
			$ends[] = $track[array_key_last($track)];
		}

		return array_map(
			static fn(array $point): array => $point + ['userId' => $userId],
			$ends,
		);
	}

	/**
	 * Without a selector the map is drawn for the viewer and his team, so the answer is taken from that read rather
	 * than from a second one, which would build the team again where the cache gives no generation of the structure.
	 *
	 * @param int[] $subscribedUserIds whom the map is drawn for: without a selector, the viewer and his team
	 */
	private static function hasSubordinates(int $viewerId, array $mapEntities, array $subscribedUserIds): bool
	{
		if ($viewerId > 0 && $mapEntities === [])
		{
			// the team of a viewer never holds the viewer himself
			return array_diff($subscribedUserIds, [$viewerId]) !== [];
		}

		return DepartmentProvider::hasSubordinates($viewerId);
	}

	private static function wantsFlatList(string $withFlatList): bool
	{
		return !in_array(mb_strtolower($withFlatList), self::FLAT_LIST_REFUSALS, true);
	}

	private function canViewEmployee(int $targetUserId): bool
	{
		$currentUserId = (int)$this->getCurrentUser()?->getId();
		if (DepartmentProvider::isAccessibleEmployee($currentUserId, $targetUserId))
		{
			return true;
		}

		$this->addError(new \Bitrix\Main\Error('Access denied', 403));

		return false;
	}
}
