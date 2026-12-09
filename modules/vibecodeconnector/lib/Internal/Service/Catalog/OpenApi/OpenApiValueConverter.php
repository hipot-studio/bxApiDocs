<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi;

use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

final class OpenApiValueConverter
{
	private const PROCESS_OFFSET_PATTERN = '#^(.+)\s\[(-?\d+)]$#';
	private const ISO_DATE_PATTERN = '#^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}|$)#';
	private const BOOLEAN_VALUES = [
		'Y' => true, 'N' => false,
		'1' => true, '0' => false,
		'true' => true, 'false' => false,
	];
	private const USER_FORMAT = 'b24-user';
	private const USER_CODE_PATTERN = '#^user_(\d+)$#';

	public function toRequest(array $schema, array $values): Result
	{
		$result = new Result();
		$payload = [];

		foreach ($this->getProperties($schema) as $name => $property)
		{
			$value = $values[$name] ?? null;
			if ($value === null || $value === '' || $value === [])
			{
				continue;
			}

			$converted = $this->convertForRequest($property, $value);
			if ($converted === null)
			{
				$result->addError(new Error(
					(string)Loc::getMessage('VIBECODECONNECTOR_APP_VALUE_CONVERTER_MISTYPED_VALUE', [
						'#FIELD#' => is_string($property['title'] ?? null) ? $property['title'] : (string)$name,
					]),
					'MISTYPED_VALUE',
					['field' => $name],
				));

				continue;
			}

			$payload[$name] = $converted;
		}

		if ($result->isSuccess())
		{
			$result->setData(['payload' => $payload]);
		}

		return $result;
	}

	public function fromResponse(array $schema, mixed $body): array
	{
		$values = [];
		foreach ($this->getProperties($schema) as $name => $property)
		{
			$value = is_array($body) ? ($body[$name] ?? null) : null;
			$format = $property['format'] ?? null;
			$itemsFormat = $this->getDateItemsFormat($property);
			if (is_string($value) && ($format === 'date' || $format === 'date-time'))
			{
				$value = $this->parseIsoDate($value, $format === 'date-time')?->toString();
			}
			elseif (is_array($value) && $itemsFormat !== null)
			{
				$value = array_map(
					fn(mixed $item) => is_string($item)
						? $this->parseIsoDate($item, $itemsFormat === 'date-time')?->toString()
						: null,
					$value,
				);
			}

			$values[$name] = $this->restoreObjects($property, $value);
		}

		return $values;
	}

	private function restoreObjects(array $property, mixed $value): mixed
	{
		$type = $this->getType($property);
		if ($type === 'object' && $value === [])
		{
			return new \stdClass();
		}

		if ($type === 'object' && (is_array($value) || $value instanceof \stdClass))
		{
			foreach ($this->getProperties($property) as $name => $nested)
			{
				if (is_array($value) && array_key_exists($name, $value))
				{
					$value[$name] = $this->restoreObjects($nested, $value[$name]);
				}
				elseif ($value instanceof \stdClass && property_exists($value, (string)$name))
				{
					$value->{$name} = $this->restoreObjects($nested, $value->{$name});
				}
			}
		}
		elseif ($type === 'array' && is_array($value) && is_array($property['items'] ?? null))
		{
			$value = array_map(fn(mixed $item) => $this->restoreObjects($property['items'], $item), $value);
		}

		return $value;
	}

	private function getProperties(array $schema): array
	{
		$properties = $schema['properties'] ?? [];

		return is_array($properties) ? array_filter($properties, 'is_array') : [];
	}

	private function convertForRequest(array $property, mixed $value): mixed
	{
		return match ($this->getType($property))
		{
			'string' => $this->convertString($property['format'] ?? null, $value),
			'integer' => $this->isUser($property) ? $this->convertUser($value) : $this->convertInteger($value),
			'number' => (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
				? $value + 0
				: null,
			'boolean' => $this->convertBoolean($value),
			'array' => $this->convertList($property, $value),
			'object' => $this->convertStructure($value, false),
			default => $value,
		};
	}

	private function convertInteger(mixed $value): ?int
	{
		if (is_bool($value))
		{
			return null;
		}

		$integer = filter_var($value, FILTER_VALIDATE_INT);

		return $integer === false ? null : $integer;
	}

	public function isUser(array $property): bool
	{
		return $this->getType($property) === 'integer' && ($property['format'] ?? null) === self::USER_FORMAT;
	}

	private function convertUser(mixed $value): ?int
	{
		if (is_string($value) && preg_match(self::USER_CODE_PATTERN, $value, $matches))
		{
			$value = $matches[1];
		}

		return $this->convertInteger($value);
	}

	private function convertBoolean(mixed $value): ?bool
	{
		if (is_bool($value))
		{
			return $value;
		}

		return is_int($value) || is_string($value) ? (self::BOOLEAN_VALUES[(string)$value] ?? null) : null;
	}

	public function getType(array $property): ?string
	{
		$type = $property['type'] ?? null;
		if (is_array($type))
		{
			$type = array_values(array_diff($type, ['null']))[0] ?? null;
		}

		return is_string($type) ? $type : null;
	}

	private function convertString(mixed $format, mixed $value): ?string
	{
		if ($format === 'date-time')
		{
			return $this->parseProcessDate($value, true)?->format(DATE_ATOM);
		}

		if ($format === 'date')
		{
			return $this->parseProcessDate($value, false)?->format('Y-m-d');
		}

		return (is_string($value) || is_int($value) || is_float($value)) ? (string)$value : null;
	}

	private function convertList(array $property, mixed $value): ?array
	{
		$list = $this->convertStructure($value, true);
		$items = is_array($property['items'] ?? null) ? $property['items'] : [];
		if ($list !== null && $this->isUser($items))
		{
			$users = array_map($this->convertUser(...), $list);

			return in_array(null, $users, true) ? null : $users;
		}

		$itemsFormat = $this->getDateItemsFormat($property);
		if ($list === null || $itemsFormat === null)
		{
			return $list;
		}

		$dates = [];
		foreach ($list as $item)
		{
			$date = $this->convertString($itemsFormat, $item);
			if ($date === null)
			{
				return null;
			}

			$dates[] = $date;
		}

		return $dates;
	}

	private function getDateItemsFormat(array $property): ?string
	{
		$format = $this->getType($property) === 'array' ? ($property['items']['format'] ?? null) : null;

		return ($format === 'date' || $format === 'date-time') ? $format : null;
	}

	private function convertStructure(mixed $value, bool $isList): array|\stdClass|null
	{
		if (is_string($value))
		{
			try
			{
				$value = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
			}
			catch (\JsonException)
			{
				return null;
			}
		}

		if ($value instanceof \stdClass)
		{
			return $isList ? null : $value;
		}

		if (!is_array($value) || ($value && array_is_list($value) !== $isList))
		{
			return null;
		}

		return ($value || $isList) ? $value : new \stdClass();
	}

	private function parseProcessDate(mixed $value, bool $withTime): ?Date
	{
		if ($value instanceof Value\Date)
		{
			$value = $value->toSystemObject();
		}

		if ($value instanceof Date)
		{
			return $value;
		}

		if ($value instanceof \DateTimeInterface)
		{
			return DateTime::createFromTimestamp($value->getTimestamp());
		}

		if (!is_string($value))
		{
			return null;
		}

		$offset = 0;
		if (preg_match(self::PROCESS_OFFSET_PATTERN, $value, $matches))
		{
			$value = $matches[1];
			$offset = $withTime ? (int)$matches[2] : 0;
		}

		try
		{
			$date = $withTime ? new DateTime($value) : new Date($value);
		}
		catch (ObjectException)
		{
			$date = $this->parseIsoDate($value, $withTime);
		}

		if ($date === null || $offset === 0)
		{
			return $date;
		}

		return DateTime::createFromTimestamp($date->getTimestamp() - $offset);
	}

	private function parseIsoDate(string $value, bool $withTime): ?Date
	{
		if (!preg_match(self::ISO_DATE_PATTERN, $value))
		{
			return null;
		}

		try
		{
			$parsed = new \DateTimeImmutable($value);
		}
		catch (\Exception)
		{
			return null;
		}

		return $withTime
			? DateTime::createFromTimestamp($parsed->getTimestamp())->disableUserTime()
			: new Date($parsed->format('Y-m-d'), 'Y-m-d')
		;
	}
}
