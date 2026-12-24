<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\BIConnector\ExternalSource\Const\DoubleDelimiter;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class DataConnectionArgumentContract
{
	/**
	 * Tables of one manifest: every table costs a schema read of the source at prepare and twice more at
	 * creation, while the whole call spends one place of the shared BI-tools budget.
	 */
	public const MAX_MANIFEST_TABLES = 20;

	public static function forMethod(string $uri): array
	{
		$string = ['type' => 'string'];
		$id = ['type' => 'string', 'minLength' => 1];
		$integer = ['type' => 'integer', 'minimum' => 1];
		$kind = ['type' => 'string', 'enum' => ['csv', 'source1c', 'mysql', 'pgsql', 'clickhouse']];
		// An empty list is left to the table group check of the dataset form, which names the missing group.
		$groups = ['type' => 'array', 'items' => $integer, 'uniqueItems' => true];
		$external = self::object(['kind' => ['enum' => ['external']], 'sourceId' => $integer]);
		$file = self::object([
			'kind' => ['enum' => ['file']],
			'fileReference' => $string + ['pattern' => '^[1-9][0-9]*(?![\s\S])'],
			'csv' => self::object([
				'delimiter' => $string, 'encoding' => $string, 'hasHeaders' => ['type' => 'boolean'],
			]),
		], ['csv']);
		$resource = ['anyOf' => [
			$external,
			self::object(['kind' => ['enum' => ['dataset']], 'datasetId' => $integer]),
		]];
		$readable = ['anyOf' => [...$resource['anyOf'], $file]];
		$creatable = ['anyOf' => [$external, $file]];
		$method = str_starts_with($uri, 'biconnector.') ? substr($uri, strlen('biconnector.')) : '';

		return match ($method) {
			'connection.capabilities.get' => self::object(['language' => $id, 'kind' => $kind], ['kind']),
			'connection.skill.get' => self::object(['language' => $id, 'section' => $id], ['section']),
			'connection.list' => self::object(['cursor' => $id], ['cursor']),
			'connection.get' => self::object(['resourceRef' => $resource]),
			'connection.prepare' => self::object([
				'resourceRef' => $creatable, 'manifest' => self::manifestSchema(), 'tableGroupIds' => $groups,
			]),
			'connection.schema.get' => self::object(
				['resourceRef' => $readable, 'cursor' => $id, 'tableId' => $id], ['cursor', 'tableId'],
			),
			'connection.sample.get' => self::object(
				['resourceRef' => $readable, 'tableId' => $id, 'limit' => $integer + ['maximum' => 20]],
			),
			'connectiontable.add' => self::object([
				'resourceRef' => $creatable, 'manifest' => self::manifestSchema(),
				'manifestHash' => $id, 'tableGroupIds' => $groups,
			]),
			'connection.verify' => self::object(['resourceRef' => $resource]),
			default => [],
		};
	}

	public static function manifestSchema(): array
	{
		$string = ['type' => 'string'];
		$id = $string + ['minLength' => 1];
		$field = self::object([
			'externalCode' => $id,
			'name' => $string + ['pattern' => '^[A-Z][A-Z0-9_]{0,31}$'],
			'type' => ['enum' => ['int', 'string', 'double', 'date', 'datetime', 'money']],
			'label' => $string, 'visible' => ['type' => 'boolean'],
		], ['label']);
		$format = ['anyOf' => [
			self::object([
				'type' => ['enum' => ['date', 'datetime', 'money', 'timezone']], 'format' => $string,
			]),
			self::object([
				'type' => ['enum' => ['double']],
				'format' => ['enum' => array_column(DoubleDelimiter::cases(), 'value')],
			]),
		]];

		return self::object([
			'tables' => ['type' => 'array', 'items' => self::object([
				'externalTableId' => $id,
				'name' => $string + ['pattern' => '^[a-z][a-z0-9_]{0,29}$'],
				'verboseName' => $string, 'description' => $string,
				'fields' => ['type' => 'array', 'items' => $field],
				'formats' => ['type' => 'array', 'items' => $format],
			])],
			'acceptedTruncation' => ['type' => 'boolean', 'default' => false],
		], ['acceptedTruncation']);
	}

	public static function validate(string $uri, mixed $arguments, string $channel = 'rest'): Result
	{
		$schema = self::forMethod($uri);
		$valid = in_array($channel, ['rest', 'mcp'], true)
			&& $schema !== []
			&& self::matches($schema, $arguments)
		;
		if ($valid)
		{
			$arguments = self::canonicalize($arguments);
			$reference = $arguments['resourceRef'] ?? null;
			if (is_array($reference) && ($reference['kind'] ?? null) === 'file')
			{
				// A Disk object id must fit an integer, as Disk loads it by number.
				$valid = (string)(int)$reference['fileReference'] === $reference['fileReference'];
			}
			foreach ($arguments['manifest']['tables'] ?? [] as $table)
			{
				$types = array_column($table['formats'], 'type');
				$valid = $valid && count($types) === count(array_unique($types));
			}
		}

		if (!$valid)
		{
			return (new Result())->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_DATA_CONNECTION_ARGUMENT_INVALID'), 'INVALID_ARGUMENT',
			));
		}
		if (count($arguments['manifest']['tables'] ?? []) > self::MAX_MANIFEST_TABLES)
		{
			return (new Result())->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_DATA_CONNECTION_TOO_MANY_TABLES', [
					'#MAX#' => self::MAX_MANIFEST_TABLES,
				]),
				'TOO_MANY_TABLES',
			));
		}

		return new Result();
	}

	public static function normalize(string $uri, mixed $arguments): array
	{
		if (!self::validate($uri, $arguments)->isSuccess())
		{
			throw new \InvalidArgumentException('Invalid data connection arguments.');
		}
		$arguments = (array)$arguments;
		if (isset($arguments['manifest']))
		{
			$arguments['manifest'] = (array)$arguments['manifest'];
			$arguments['manifest']['acceptedTruncation'] ??= false;
		}

		if (isset($arguments['tableGroupIds']))
		{
			sort($arguments['tableGroupIds'], SORT_NUMERIC);
		}

		return self::canonicalize($arguments);
	}

	public static function canonicalize(mixed $value): mixed
	{
		if ($value instanceof \stdClass)
		{
			$value = (array)$value;
		}
		if (!is_array($value))
		{
			return $value;
		}
		if (!array_is_list($value))
		{
			ksort($value, SORT_STRING);
		}
		foreach ($value as &$item)
		{
			$item = self::canonicalize($item);
		}

		return $value;
	}

	private static function object(array $properties, array $optional = []): array
	{
		return [
			'type' => 'object', 'properties' => $properties,
			'required' => array_values(array_diff(array_keys($properties), $optional)),
			'additionalProperties' => false,
		];
	}

	private static function matches(array $schema, mixed $value): bool
	{
		if (isset($schema['anyOf']))
		{
			foreach ($schema['anyOf'] as $variant)
			{
				if (self::matches($variant, $value))
				{
					return true;
				}
			}

			return false;
		}
		if (isset($schema['enum']) && !in_array($value, $schema['enum'], true))
		{
			return false;
		}
		$type = $schema['type'] ?? null;
		if ($type === 'object')
		{
			if ($value instanceof \stdClass)
			{
				$value = (array)$value;
			}
			if (!is_array($value) || ($value !== [] && array_is_list($value)))
			{
				return false;
			}
			if (
				array_diff(array_keys($value), array_keys($schema['properties'])) !== []
				|| array_diff($schema['required'], array_keys($value)) !== []
			)
			{
				return false;
			}
			foreach ($value as $name => $item)
			{
				if (!self::matches($schema['properties'][$name], $item))
				{
					return false;
				}
			}
		}
		elseif ($type === 'array')
		{
			if (!is_array($value) || !array_is_list($value) || count($value) < ($schema['minItems'] ?? 0))
			{
				return false;
			}
			if (($schema['uniqueItems'] ?? false) && count($value) !== count(array_unique($value, SORT_REGULAR)))
			{
				return false;
			}
			foreach ($value as $item)
			{
				if (!self::matches($schema['items'], $item))
				{
					return false;
				}
			}
		}
		elseif ($type === 'string')
		{
			if (!is_string($value) || mb_strlen($value) < ($schema['minLength'] ?? 0))
			{
				return false;
			}
			if (isset($schema['pattern']) && preg_match('~' . $schema['pattern'] . '~D', $value) !== 1)
			{
				return false;
			}
		}
		elseif ($type === 'integer')
		{
			return is_int($value)
				&& $value >= ($schema['minimum'] ?? PHP_INT_MIN)
				&& $value <= ($schema['maximum'] ?? PHP_INT_MAX)
			;
		}
		elseif ($type === 'boolean')
		{
			return is_bool($value);
		}

		return true;
	}
}
