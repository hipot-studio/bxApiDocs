<?php

namespace Bitrix\Crm\V2\Internal\Integration\Sale\Location;

use Bitrix\Main\Loader;
use Bitrix\Sale\Delivery\Helper as DeliveryHelper;
use Bitrix\Sale\Location\Admin\LocationHelper;
use Bitrix\Sale\Location\LocationTable;
use Bitrix\Sale\Location\Name;
use Bitrix\Sale\Location\TypeTable;

final class LocationDetailsGateway
{
	public function isAvailable(): bool
	{
		return Loader::includeModule('sale') && \CSaleLocation::isLocationProEnabled();
	}

	public function getFormData(int $id): array
	{
		return LocationHelper::getFormData($id);
	}

	public function getTypeList(): array
	{
		return LocationHelper::getTypeList();
	}

	public function getInstalledLanguages(): array
	{
		return LocationHelper::getLanguageList();
	}

	public function getVisibleServices(): array
	{
		$services = LocationHelper::getExternalServicesList();
		if (DeliveryHelper::getPortalZone() === 'ua')
		{
			unset($services[LocationHelper::getYandexMarketExternalServiceId()]);
		}

		return $services;
	}

	public function getParentBounds(int $id): ?array
	{
		return LocationTable::query()
			->setSelect(['ID', 'LEFT_MARGIN', 'RIGHT_MARGIN'])
			->where('ID', $id)
			->fetch() ?: null
		;
	}

	public function getCurrentBounds(int $id): ?array
	{
		return LocationTable::query()
			->setSelect(['LEFT_MARGIN', 'RIGHT_MARGIN'])
			->where('ID', $id)
			->fetch() ?: null
		;
	}

	public function typeExists(int $id): bool
	{
		return (bool)TypeTable::getById($id)->fetch();
	}

	public function locationExists(int $id): bool
	{
		return (bool)LocationTable::getById($id)->fetch();
	}

	public function add(array $data): array
	{
		return LocationHelper::add($data);
	}

	public function update(int $id, array $data): array
	{
		$result = LocationHelper::update($id, $data);
		if (!$result['success'])
		{
			return $result;
		}

		$clearedCoordinates = [];
		foreach (['LATITUDE', 'LONGITUDE'] as $field)
		{
			if (array_key_exists($field, $data) && $data[$field] === null)
			{
				$clearedCoordinates[$field] = null;
			}
		}
		if ($clearedCoordinates === [])
		{
			return $result;
		}

		$clearResult = LocationTable::updateExtended($id, $clearedCoordinates, ['RESET_LEGACY' => false]);
		if (!$clearResult->isSuccess())
		{
			return ['success' => false, 'errors' => $clearResult->getErrorMessages()];
		}

		return $result;
	}

	public function getParentTitle(int $parentId, string $language): string
	{
		if ($parentId <= 0)
		{
			return '';
		}

		$rows = Name\LocationTable::query()
			->setSelect(['LANGUAGE_ID', 'NAME'])
			->where('LOCATION_ID', $parentId)
			->setOrder(['LANGUAGE_ID' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;

		$names = [];
		foreach ($rows as $row)
		{
			if ((string)$row['NAME'] !== '')
			{
				$names[(string)$row['LANGUAGE_ID']] ??= (string)$row['NAME'];
			}
		}

		return $names[$language] ?? $names['en'] ?? (string)(reset($names) ?: '');
	}
}
