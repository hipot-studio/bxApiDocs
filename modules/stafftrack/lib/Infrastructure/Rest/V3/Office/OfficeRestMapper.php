<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Exception\UnknownDtoPropertyException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficeItemDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficePhotoDto;
use Bitrix\StaffTrack\Item\Office;
use Bitrix\StaffTrack\Item\OfficeManager;
use Bitrix\StaffTrack\Item\OfficePhoto;
use Bitrix\StaffTrack\Public\Command\Office\OfficeDto;

final class OfficeRestMapper
{
	private const ENTITY_NAME = 'office';
	private const FIELDS_PREFIX = 'fields.';
	private const ADDRESS = 'address';
	private const OFFICE_MANAGER = 'officeManager';
	private const WORKING_HOURS = 'workingHours';
	private const WORKING_DAYS = 'workingDays';
	private const WORKING_HOURS_TYPE = '{from: HH:MM, to: HH:MM}';
	private const TIME_PATTERN = '/^([01]\d|2[0-3]):([0-5]\d)$/';
	private const MINUTES_IN_HOUR = 60;

	private const FIELD_TYPES = [
		'title' => 'string',
		self::ADDRESS => 'array',
		'geoRadius' => 'int',
		'description' => '?string',
		self::WORKING_HOURS => '?array',
		self::WORKING_DAYS => '?array',
		self::OFFICE_MANAGER => '?array',
	];

	private const ADDRESS_FIELD_TYPES = [
		'latitude' => 'float',
		'longitude' => 'float',
		'value' => '?string',
	];
	private const ADDRESS_OPTIONAL_FIELDS = ['value'];

	private const OFFICE_MANAGER_ID = 'id';
	private const OFFICE_MANAGER_READ_ONLY_FIELDS = ['name'];

	public function toItemDto(Office $office): OfficeItemDto
	{
		$photos = [];
		foreach ($office->photos as $photo)
		{
			$photos[] = $this->toPhotoDto($photo)->toArray();
		}

		$item = new OfficeItemDto();
		$item->id = $office->id;
		$item->title = $office->title;
		$item->description = $office->description === '' ? null : $office->description;
		$item->address = $office->address->toArray();
		$item->geoRadius = $office->geoZoneRadius;
		$item->workingHours = $office->workingHours?->toArray();
		$item->workingDays = array_values($office->workingDays);
		$item->officeManager = $this->toOfficeManager($office->officeManager);
		$item->staffVisibility = $office->staffVisibility->value;
		$item->photos = $photos;
		$item->assignedCount = $office->assignedCount;

		return $item;
	}

	public function toEditableFields(Office $office): array
	{
		return array_intersect_key(get_object_vars($this->toItemDto($office)), self::FIELD_TYPES);
	}

	public function toPhotoDto(OfficePhoto $photo): OfficePhotoDto
	{
		return OfficePhotoDto::fromPhoto($photo);
	}

	/**
	 * @throws UnknownDtoPropertyException
	 * @throws InvalidRequestFieldTypeException
	 */
	public function toCommandDto(array $fields): OfficeDto
	{
		foreach ($fields as $name => $value)
		{
			$type = self::FIELD_TYPES[$name] ?? null;
			if ($type === null)
			{
				throw new UnknownDtoPropertyException(self::ENTITY_NAME, (string)$name);
			}

			if (!$this->matchesType($value, $type))
			{
				throw new InvalidRequestFieldTypeException(self::FIELDS_PREFIX . $name, ltrim($type, '?'));
			}
		}

		if (array_key_exists(self::ADDRESS, $fields))
		{
			$address = $fields[self::ADDRESS];
			unset($fields[self::ADDRESS]);
			$fields = $this->flattenAddress($address) + $fields;
		}

		if (array_key_exists(self::OFFICE_MANAGER, $fields))
		{
			$fields['officeManagerId'] = $this->toOfficeManagerId($fields[self::OFFICE_MANAGER]);
			unset($fields[self::OFFICE_MANAGER]);
		}

		$workingHours = $fields[self::WORKING_HOURS] ?? null;
		unset($fields[self::WORKING_HOURS]);

		if ($workingHours !== null)
		{
			$fields['workTimeFrom'] = $this->toMinutes($workingHours, 'from');
			$fields['workTimeTo'] = $this->toMinutes($workingHours, 'to');
		}

		if (array_key_exists(self::WORKING_DAYS, $fields))
		{
			$fields['workDays'] = $fields[self::WORKING_DAYS];
			unset($fields[self::WORKING_DAYS]);
		}

		return OfficeDto::createFromArray($fields);
	}

	/**
	 * @throws UnknownDtoPropertyException
	 * @throws InvalidRequestFieldTypeException
	 */
	private function flattenAddress(array $address): array
	{
		foreach (array_keys($address) as $name)
		{
			if (!isset(self::ADDRESS_FIELD_TYPES[$name]))
			{
				throw new UnknownDtoPropertyException(self::ENTITY_NAME, self::ADDRESS . '.' . $name);
			}
		}

		$flat = [];
		foreach (self::ADDRESS_FIELD_TYPES as $name => $type)
		{
			$given = array_key_exists($name, $address);
			if (!$given && in_array($name, self::ADDRESS_OPTIONAL_FIELDS, true))
			{
				continue;
			}

			if (!$given || !$this->matchesType($address[$name], $type))
			{
				throw new InvalidRequestFieldTypeException(
					self::FIELDS_PREFIX . self::ADDRESS . '.' . $name,
					ltrim($type, '?'),
				);
			}

			$flat[$name === 'value' ? self::ADDRESS : $name] = $address[$name];
		}

		return $flat;
	}

	/**
	 * @throws UnknownDtoPropertyException
	 * @throws InvalidRequestFieldTypeException
	 */
	private function toOfficeManagerId(?array $officeManager): ?int
	{
		if ($officeManager === null)
		{
			return null;
		}

		foreach (array_keys($officeManager) as $name)
		{
			if ($name !== self::OFFICE_MANAGER_ID && !in_array($name, self::OFFICE_MANAGER_READ_ONLY_FIELDS, true))
			{
				throw new UnknownDtoPropertyException(self::ENTITY_NAME, self::OFFICE_MANAGER . '.' . $name);
			}
		}

		$id = $officeManager[self::OFFICE_MANAGER_ID] ?? null;
		if (!is_int($id))
		{
			throw new InvalidRequestFieldTypeException(
				self::FIELDS_PREFIX . self::OFFICE_MANAGER . '.' . self::OFFICE_MANAGER_ID,
				'int',
			);
		}

		if ($id < 0)
		{
			throw new RequestValidationException([
				new Error(
					(string)Loc::getMessage('STAFFTRACK_REST_OFFICE_MANAGER_ID_NEGATIVE'),
					self::FIELDS_PREFIX . self::OFFICE_MANAGER . '.' . self::OFFICE_MANAGER_ID,
				),
			]);
		}

		return $id;
	}

	private function toOfficeManager(?OfficeManager $officeManager): ?array
	{
		if ($officeManager === null)
		{
			return null;
		}

		return [
			'id' => $officeManager->id,
			'name' => $officeManager->name,
		];
	}

	private function matchesType(mixed $value, string $type): bool
	{
		if (str_starts_with($type, '?'))
		{
			if ($value === null)
			{
				return true;
			}

			$type = substr($type, 1);
		}

		return match ($type)
		{
			'string' => is_string($value),
			'float' => is_int($value) || is_float($value),
			'int' => is_int($value),
			'array' => is_array($value),
			default => false,
		};
	}

	/**
	 * @throws InvalidRequestFieldTypeException
	 */
	private function toMinutes(array $workingHours, string $edge): int
	{
		$time = $workingHours[$edge] ?? null;
		if (
			count($workingHours) !== 2
			|| !is_string($time)
			|| preg_match(self::TIME_PATTERN, $time, $matches) !== 1
		)
		{
			throw new InvalidRequestFieldTypeException(
				self::FIELDS_PREFIX . self::WORKING_HOURS,
				self::WORKING_HOURS_TYPE,
			);
		}

		return (int)$matches[1] * self::MINUTES_IN_HOUR + (int)$matches[2];
	}
}
