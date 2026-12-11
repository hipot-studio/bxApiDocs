<?php

namespace Bitrix\Crm\V2\Internal\Service\Location;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\Sale\Location\LocationDetailsGateway;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Throwable;

Loc::loadMessages(__FILE__);

final class LocationDetailsService
{
	private const FIELD_NAMES = ['code', 'sort', 'parentId', 'typeId', 'latitude', 'longitude'];
	private LocationDetailsGateway $locationGateway;

	public function __construct()
	{
		$this->locationGateway = new LocationDetailsGateway();
	}

	public function getBootstrap(?int $id, mixed $parentId, string $returnUrl): Result
	{
		$result = $this->checkAvailability();
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($id !== null && $id <= 0)
		{
			return $result->addError($this->error('NOT_FOUND'));
		}

		$data = [];
		if ($id !== null)
		{
			try
			{
				$data = $this->locationGateway->getFormData($id);
			}
			catch (Throwable)
			{
				return $result->addError($this->error('NOT_FOUND'));
			}
		}

		$languages = $this->getLanguages();
		$names = [];
		foreach ($languages as $language)
		{
			$languageCode = mb_strtoupper($language['id']);
			$names[$language['id']] = [
				'name' => (string)($data['NAME_' . $languageCode] ?? ''),
				'shortName' => (string)($data['SHORT_NAME_' . $languageCode] ?? ''),
			];
		}

		$typeOptions = [];
		foreach ($this->locationGateway->getTypeList() as $typeId => $title)
		{
			$typeOptions[] = ['id' => (int)$typeId, 'title' => (string)$title];
		}

		$visibleServices = $this->getVisibleServices();
		$serviceOptions = [];
		foreach ($visibleServices as $serviceId => $service)
		{
			$serviceOptions[] = ['id' => (int)$serviceId, 'code' => (string)$service['CODE']];
		}

		$external = [];
		foreach ($data['EXTERNAL'] ?? [] as $row)
		{
			if (isset($visibleServices[(int)$row['SERVICE_ID']]))
			{
				$external[] = [
					'id' => (int)$row['ID'],
					'serviceId' => (int)$row['SERVICE_ID'],
					'xmlId' => (string)$row['XML_ID'],
				];
			}
		}

		$router = Container::getInstance()->getRouter();
		$selectedParentId = $id === null ? $this->positiveOrZero($parentId) : (int)($data['PARENT_ID'] ?? 0);
		$bootstrap = [
			'fields' => [
				'code' => (string)($data['CODE'] ?? ''),
				'sort' => (string)($data['SORT'] ?? '100'),
				'parentId' => $selectedParentId,
				'typeId' => (int)($data['TYPE_ID'] ?? 0),
				'latitude' => (string)($data['LATITUDE'] ?? ''),
				'longitude' => (string)($data['LONGITUDE'] ?? ''),
			],
			'names' => $names,
			'languages' => $languages,
			'typeOptions' => $typeOptions,
			'serviceOptions' => $serviceOptions,
			'external' => $external,
			'urls' => [
				'listUrl' => $router->getLocationsListUrl()->getUri(),
				'editUrlTemplate' => $router->getLocationEditUrlTemplate()->getUri(),
				'returnUrl' => $this->getSafeReturnUrl($returnUrl),
			],
		];
		if ($id !== null)
		{
			$bootstrap['id'] = $id;
		}

		return $result->setData($bootstrap);
	}

	public function save(?int $id, array $fields, array $names, array $external): Result
	{
		$result = $this->checkAvailability();
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($id !== null && $id <= 0)
		{
			return $result->addError($this->error('NOT_FOUND'));
		}

		$originalExternal = [];
		if ($id !== null)
		{
			try
			{
				$originalExternal = $this->locationGateway->getFormData($id)['EXTERNAL'] ?? [];
			}
			catch (Throwable)
			{
				return $result->addError($this->error('NOT_FOUND'));
			}
		}

		$data = $this->normalizeFields($fields, $id, $result);
		$this->normalizeNames($names, $data, $result);
		$this->normalizeExternal($external, $originalExternal, $data, $result);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$saved = $id === null
				? $this->locationGateway->add($data)
				: $this->locationGateway->update($id, $data)
			;
			if (empty($saved['success']))
			{
				$this->rollbackTransaction($connection);
				foreach ($saved['errors'] ?? [] as $message)
				{
					if (is_string($message) && trim($message) !== '')
					{
						$result->addError(new Error($message, 'CRM_LOCATION_SAVE_FAILED'));
					}
				}

				return $result->isSuccess()
					? $result->addError($this->error('SAVE_FAILED'))
					: $result
				;
			}

			$savedId = $id ?? (int)($saved['id'] ?? 0);
			if ($savedId <= 0)
			{
				$this->rollbackTransaction($connection);

				return $result->addError($this->error('SAVE_FAILED'));
			}

			$router = Container::getInstance()->getRouter();
			$editUrl = $router->getLocationEditUrl($savedId)->getUri();
			$connection->commitTransaction();

			return $result->setData(['id' => $savedId, 'editUrl' => $editUrl]);
		}
		catch (Throwable)
		{
			$this->rollbackTransaction($connection);

			return $result->addError($this->error('SAVE_FAILED'));
		}
	}

	private function checkAvailability(): Result
	{
		$result = new Result();
		if (!$this->locationGateway->isAvailable())
		{
			$result->addError($this->error('UNAVAILABLE'));
		}

		return $result;
	}

	private function rollbackTransaction(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}

	private function normalizeFields(array $fields, ?int $id, Result $result): array
	{
		foreach (array_keys($fields) as $field)
		{
			if (!in_array($field, self::FIELD_NAMES, true))
			{
				$result->addError($this->error('INVALID_FIELD'));
			}
		}

		$data = [];
		$code = $fields['code'] ?? '';
		if (!is_string($code) || mb_strlen(trim($code)) > 100)
		{
			$result->addError($this->error('INVALID_FIELD', 'code'));
		}
		else
		{
			$data['CODE'] = trim($code);
		}

		$sort = $fields['sort'] ?? '';
		if ($sort === '')
		{
			$sort = 100;
		}
		$normalizedSort = $this->toNonNegativeInt($sort);
		if ($normalizedSort === null)
		{
			$result->addError($this->error('INVALID_FIELD', 'sort'));
		}
		else
		{
			$data['SORT'] = $normalizedSort;
		}

		foreach (['parentId' => 'PARENT_ID', 'typeId' => 'TYPE_ID'] as $field => $dataField)
		{
			$value = $fields[$field] ?? 0;
			$normalizedValue = $this->toNonNegativeInt($value);
			if ($normalizedValue === null)
			{
				$result->addError($this->error('INVALID_FIELD', $field));
				continue;
			}
			$data[$dataField] = $normalizedValue;
		}

		if (isset($data['PARENT_ID']) && $data['PARENT_ID'] > 0)
		{
			$parent = $this->locationGateway->getParentBounds($data['PARENT_ID']);
			if ($parent === null)
			{
				$result->addError($this->error('INVALID_FIELD', 'parentId'));
			}
			elseif ($id !== null)
			{
				$current = $this->locationGateway->getCurrentBounds($id);
				if (
					$current !== null
					&& (int)$parent['LEFT_MARGIN'] >= (int)$current['LEFT_MARGIN']
					&& (int)$parent['RIGHT_MARGIN'] <= (int)$current['RIGHT_MARGIN']
				)
				{
					$result->addError($this->error('INVALID_FIELD', 'parentId'));
				}
			}
		}
		if (isset($data['TYPE_ID']) && !$this->locationGateway->typeExists($data['TYPE_ID']))
		{
			$result->addError($this->error('INVALID_FIELD', 'typeId'));
		}

		foreach (['latitude' => 90, 'longitude' => 180] as $field => $maximum)
		{
			$value = $fields[$field] ?? '';
			if ($value === '')
			{
				$data[mb_strtoupper($field)] = null;
				continue;
			}
			if (!is_scalar($value) || !is_numeric((string)$value) || abs((float)$value) > $maximum)
			{
				$result->addError($this->error('INVALID_FIELD', $field));
				continue;
			}
			$data[mb_strtoupper($field)] = (string)$value;
		}

		return $data;
	}

	private function normalizeNames(array $names, array &$data, Result $result): void
	{
		$allowed = array_column($this->getLanguages(), 'id');
		$hasName = false;
		foreach ($names as $languageId => $row)
		{
			if (!in_array($languageId, $allowed, true) || !is_array($row))
			{
				$result->addError($this->error('INVALID_FIELD', 'names'));
				continue;
			}
			if (array_diff(array_keys($row), ['name', 'shortName']) !== [])
			{
				$result->addError($this->error('INVALID_FIELD', 'names.' . $languageId . '.name'));
				continue;
			}
			$name = $row['name'] ?? '';
			$shortName = $row['shortName'] ?? '';
			if (!is_string($name) || !is_string($shortName) || mb_strlen($name) > 255 || mb_strlen($shortName) > 255)
			{
				$result->addError($this->error('INVALID_FIELD', 'names.' . $languageId . '.name'));
				continue;
			}
			$hasName = $hasName || trim($name) !== '';
			$data['NAME_' . mb_strtoupper($languageId)] = trim($name);
			$data['SHORT_NAME_' . mb_strtoupper($languageId)] = trim($shortName);
		}
		if (!$hasName)
		{
			$result->addError($this->error('INVALID_FIELD', 'names'));
		}
	}

	private function normalizeExternal(array $external, array $original, array &$data, Result $result): void
	{
		$visibleServices = $this->getVisibleServices();
		$data['EXTERNAL'] = [];
		$usedIds = [];
		foreach ($external as $index => $row)
		{
			if (!is_array($row))
			{
				$result->addError($this->error('INVALID_FIELD'));
				continue;
			}
			if (array_diff(array_keys($row), ['id', 'key', 'serviceId', 'xmlId', 'removed']) !== [])
			{
				$result->addError($this->error('INVALID_FIELD'));
				continue;
			}
			$key = $row['key'] ?? (string)$index;
			if (!is_string($key) || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $key) !== 1)
			{
				$result->addError($this->error('INVALID_FIELD'));
				continue;
			}
			$rowId = $row['id'] ?? null;
			$normalizedRowId = $rowId === null ? null : $this->toNonNegativeInt($rowId);
			if ($rowId !== null && ($normalizedRowId === null || $normalizedRowId <= 0))
			{
				$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.xmlId'));
				continue;
			}
			$rowId = $normalizedRowId;
			if ($rowId !== null && (!isset($original[$rowId]) || isset($usedIds[$rowId])))
			{
				$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.xmlId'));
				continue;
			}
			if ($rowId !== null)
			{
				$usedIds[$rowId] = true;
			}
			$removed = $row['removed'] ?? false;
			if (!is_bool($removed))
			{
				$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.xmlId'));
				continue;
			}
			if ($removed && $rowId === null)
			{
				continue;
			}
			if ($rowId !== null && !isset($visibleServices[(int)$original[$rowId]['SERVICE_ID']]))
			{
				$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.serviceId'));
				continue;
			}
			if ($removed)
			{
				if ((string)$original[$rowId]['XML_ID'] === '')
				{
					$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.xmlId'));
					continue;
				}
				$data['EXTERNAL'][$rowId] = [
					'SERVICE_ID' => (int)$original[$rowId]['SERVICE_ID'],
					'XML_ID' => (string)$original[$rowId]['XML_ID'],
					'REMOVE' => 1,
				];
				continue;
			}

			$serviceId = $row['serviceId'] ?? null;
			$xmlId = $row['xmlId'] ?? null;
			$normalizedServiceId = $this->toNonNegativeInt($serviceId);
			if ($normalizedServiceId === null || $normalizedServiceId <= 0
				|| !isset($visibleServices[$normalizedServiceId]))
			{
				$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.serviceId'));
				continue;
			}
			if (!is_string($xmlId) || trim($xmlId) === '' || mb_strlen($xmlId) > 255)
			{
				$result->addError($this->error('INVALID_FIELD', 'external.' . $key . '.xmlId'));
				continue;
			}
			$data['EXTERNAL'][$rowId ?? ('new_' . $index)] = [
				'SERVICE_ID' => $normalizedServiceId,
				'XML_ID' => trim($xmlId),
			];
		}
	}

	private function getLanguages(): array
	{
		$installed = $this->locationGateway->getInstalledLanguages();
		$languages = [];
		$language = new \CLanguage();
		$rows = $language->GetList();
		while ($row = $rows->Fetch())
		{
			$id = (string)$row['LANGUAGE_ID'];
			if (isset($installed[$id]))
			{
				$languages[] = ['id' => $id, 'title' => (string)($row['NAME'] ?: $id)];
			}
		}

		return $languages;
	}

	private function getVisibleServices(): array
	{
		return $this->locationGateway->getVisibleServices();
	}

	private function positiveOrZero(mixed $value): int
	{
		$id = $this->toNonNegativeInt($value) ?? 0;
		return $id > 0 && $this->locationGateway->locationExists($id) ? $id : 0;
	}

	private function toNonNegativeInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= 0 ? $value : null;
		}
		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}
		$digits = ltrim($value, '0');
		if ($digits === '')
		{
			return 0;
		}
		$maximum = (string)PHP_INT_MAX;
		if (mb_strlen($digits) > mb_strlen($maximum)
			|| (mb_strlen($digits) === mb_strlen($maximum) && strcmp($digits, $maximum) > 0))
		{
			return null;
		}

		return (int)$digits;
	}

	private function getSafeReturnUrl(string $url): string
	{
		$default = Container::getInstance()->getRouter()->getLocationsListUrl()->getUri();
		if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//'))
		{
			return $default;
		}
		$uri = new \Bitrix\Main\Web\Uri($url);
		if ($uri->getHost() !== '' || $uri->isPathTraversal())
		{
			return $default;
		}

		return $uri->getUri();
	}

	private function error(string $code, ?string $field = null): Error
	{
		return new Error(
			Loc::getMessage('CRM_LOCATION_DETAILS_' . $code),
			'CRM_LOCATION_' . $code,
			$field === null ? null : ['field' => $field],
		);
	}
}
