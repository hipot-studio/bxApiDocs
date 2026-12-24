<?php

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\Timeman\WorkDayService;
use Bitrix\StaffTrack\Internal\Integration\Im\MessageService;
use Bitrix\StaffTrack\Internal\Integration\Pull;

class CheckInFormProvider
{
	public function load(
		int $userId,
		?float $latitude = null,
		?float $longitude = null,
		?string $dialogId = null,
	): Result
	{
		$result = new Result();
		$data = [];

		Pull\PushSender::subscribeToTag(Pull\Tag::getUserTag($userId));

		if ($latitude !== null && $longitude !== null)
		{
			$geoData = $this->prepareGeoData($latitude, $longitude);
			if (!$geoData->isSuccess())
			{
				return $result->addErrors($geoData->getErrors());
			}

			$data = $geoData->getData();
		}

		$isFirstManualCheckIn = (new CheckInProvider())->isFirstManualCheckInToday($userId);

		$result->setData([
			...$data,
			'workDaySettings' => WorkDayService::getWorkTime($userId),
			'enabledBySettings' => Feature::isCheckInEnabledBySettings(),
			'isFirstManualCheckIn' => $isFirstManualCheckIn,
			...$this->prepareDialogData($userId, $dialogId),
		]);

		return $result;
	}

	private function prepareGeoData(float $latitude, float $longitude): Result
	{
		$geoProvider = new GeoProvider($latitude, $longitude);

		$snapshotData = $this->prepareSnapshotData($geoProvider);
		if (!$snapshotData->isSuccess())
		{
			return $snapshotData;
		}

		$addressData = $this->prepareAddressData($geoProvider);
		if (!$addressData->isSuccess())
		{
			return $addressData;
		}

		$result = new Result();
		$result->setData([
			'address' => $addressData->getData(),
			'snapshot' => $snapshotData->getData(),
		]);

		return $result;
	}

	private function prepareSnapshotData(GeoProvider $geoProvider): Result
	{
		$result = new Result();

		$snapshot = $geoProvider->generateSnapshot();
		if (!$snapshot->isSuccess())
		{
			return $result->addErrors($snapshot->getErrors());
		}

		$snapshotUrl = $snapshot->getData()['snapshotUrl'];
		$signer = new Signer();

		$result->setData([
			'signedImageUrl' => $signer->sign($snapshotUrl),
			'imageUrl' => $snapshotUrl,
		]);

		return $result;
	}

	private function prepareAddressData(GeoProvider $geoProvider): Result
	{
		$result = new Result();

		$addressResult = $geoProvider->generateAddress();
		if (!$addressResult->isSuccess())
		{
			return $result->addErrors($addressResult->getErrors());
		}

		$addressData = $addressResult->getData();
		$signer = new Signer();

		$result->setData([
			'signedAddress' => $signer->sign($addressData['address']),
			'address' => $addressData['address'],
			'locationExternalId' => $addressData['externalId'],
			'locationSourceCode' => $addressData['sourceCode'],
		]);

		return $result;
	}

	private function prepareDialogData(int $userId, ?string $requestedDialogId): array
	{
		$dialogs = $this->getAvailableDialogs($userId);

		return [
			...$this->getDialogInfo($userId, $requestedDialogId, $dialogs),
			'dialogs' => $dialogs,
		];
	}

	/**
	 * @return list<array{dialogId: string, dialogName: string|null, dialogAvatar: string|null, dialogType: string|null}>
	 */
	private function getAvailableDialogs(int $userId): array
	{
		$dialogIds = $this->readDialogIds($userId) ?? [];
		$this->preloadDialogAccess($dialogIds, $userId);

		$dialogs = [];
		foreach ($dialogIds as $dialogId)
		{
			if (!$this->canSendToDialog($dialogId, $userId))
			{
				continue;
			}

			$dialog = $this->resolveDialog($dialogId, $userId);
			if (empty($dialog['dialogId']))
			{
				continue;
			}

			$dialogs[] = [
				'dialogId' => (string)$dialog['dialogId'],
				'dialogName' => $dialog['dialogName'] ?? null,
				'dialogAvatar' => $dialog['dialogAvatar'] ?? null,
				'dialogType' => $dialog['dialogType'] ?? null,
			];
		}

		return $dialogs;
	}

	private function getDialogInfo(int $userId, ?string $requestedDialogId, array $dialogs): array
	{
		if (!empty($requestedDialogId) && $this->hasDialogAccess($requestedDialogId, $userId))
		{
			return $this->resolveDialog($requestedDialogId, $userId);
		}

		return $dialogs[0] ?? [
			'dialogId' => null,
			'dialogName' => null,
			'dialogAvatar' => null,
			'dialogType' => null,
		];
	}

	/**
	 * @return list<string>|null
	 */
	protected function readDialogIds(int $userId): ?array
	{
		return (new DialogSelectionProvider())->getLastSelectedDialogIds($userId);
	}

	/**
	 * @param list<string> $dialogIds
	 */
	protected function preloadDialogAccess(array $dialogIds, int $userId): void
	{
		MessageService::preloadUserRelations($dialogIds, $userId);
	}

	protected function canSendToDialog(string $dialogId, int $userId): bool
	{
		return MessageService::canSendToDialog($dialogId, $userId);
	}

	protected function hasDialogAccess(string $dialogId, int $userId): bool
	{
		return MessageService::hasDialogAccess($dialogId, $userId);
	}

	protected function resolveDialog(string $dialogId, int $userId): array
	{
		return MessageService::getDialogInfo($dialogId, $userId);
	}
}
