<?php

namespace Bitrix\Crm\Integration\BizProc\Document;

use Bitrix\Crm\Tracking;
use Bitrix\Crm\UtmTable;
use Bitrix\Main\Localization\Loc;

/**
 * The read-only end-to-end analytics fields of the documents of business processes.
 *
 * The source name, the pages, the channels and the UTM come from one trace, the write target of the entity
 * (the actual trace, or the newest one when all of them have an archived source). The path is the text of the
 * paths the tracking block of the details card shows. Only the requested values are read.
 */
final class TrackingFields
{
	public const PREFIX = 'TRACKING.';

	private const SOURCE_NAME = self::PREFIX . 'SOURCE_NAME';
	private const PATH = self::PREFIX . 'PATH';
	private const PAGES = self::PREFIX . 'PAGES';
	private const CHANNELS = self::PREFIX . 'CHANNELS';

	private const PATH_ITEM_SEPARATOR = ' → ';

	/**
	 * @return array<string, array> Field code => description of the field of a document.
	 */
	public static function getFields(): array
	{
		$fields = [
			self::SOURCE_NAME => self::describe(Loc::getMessage('CRM_BP_TRACKING_FIELD_SOURCE_NAME'), 'string'),
			self::PATH => self::describe(Loc::getMessage('CRM_BP_TRACKING_FIELD_PATH'), 'text'),
			self::PAGES => self::describe(Loc::getMessage('CRM_BP_TRACKING_FIELD_PAGES'), 'string', true),
			self::CHANNELS => self::describe(Loc::getMessage('CRM_BP_TRACKING_FIELD_CHANNELS'), 'string', true),
		];

		$utmNames = UtmTable::getCodeNames();
		foreach (UtmTable::getCodeList() as $code)
		{
			$fields[self::PREFIX . $code] = self::describe(
				Loc::getMessage('CRM_BP_TRACKING_FIELD_UTM', ['#UTM#' => $utmNames[$code] ?? $code]),
				'string',
			);
		}

		return $fields;
	}

	/**
	 * Whether a change of the source of the entity type is reported to the triggers «field changed»: only the
	 * classic entities report it, the documents of the other types declare the source but never report its change.
	 */
	public static function isSourceChangeTracked(int $entityTypeId): bool
	{
		return in_array(
			$entityTypeId,
			[\CCrmOwnerType::Lead, \CCrmOwnerType::Deal, \CCrmOwnerType::Contact, \CCrmOwnerType::Company],
			true,
		);
	}

	public static function isTrackingField(string $fieldId): bool
	{
		return str_starts_with($fieldId, self::PREFIX);
	}

	/**
	 * @param string[] $fieldIds Requested codes; codes outside TRACKING.* and unknown ones are ignored.
	 * @return array<string, mixed> Code => value: null for an empty single value, [] for an empty multiple one.
	 */
	public static function load(int $entityTypeId, int $entityId, array $fieldIds): array
	{
		$requested = array_intersect_key(self::getEmptyValues(), array_flip($fieldIds));
		if (empty($requested))
		{
			return [];
		}

		$traceFields = $requested;
		unset($traceFields[self::PATH]);

		$hasTrace = null;
		if (!empty($traceFields))
		{
			$trace = Tracking\EntityTrace::getWriteTarget($entityTypeId, $entityId);
			$hasTrace = $trace !== null;
			if ($trace !== null)
			{
				$requested = self::loadTraceValues($trace, $traceFields) + $requested;
			}
		}

		if (array_key_exists(self::PATH, $requested) && $hasTrace !== false)
		{
			$requested[self::PATH] = self::loadPath($entityTypeId, $entityId);
		}

		return $requested;
	}

	/**
	 * @return array The fields without the TRACKING.* keys: they are never written.
	 */
	public static function removeFrom(array $fields): array
	{
		return array_filter(
			$fields,
			static fn($fieldId): bool => !self::isTrackingField((string)$fieldId),
			ARRAY_FILTER_USE_KEY,
		);
	}

	private static function describe(?string $name, string $type, bool $isMultiple = false): array
	{
		$field = [
			'Name' => (string)$name,
			'Type' => $type,
			'Editable' => false,
			'Required' => false,
			'Filterable' => true,
		];
		if ($isMultiple)
		{
			$field['Multiple'] = true;
			$field['Default'] = [];
		}

		return $field;
	}

	/**
	 * @return array<string, null|array{}>
	 */
	private static function getEmptyValues(): array
	{
		$values = [
			self::SOURCE_NAME => null,
			self::PATH => null,
			self::PAGES => [],
			self::CHANNELS => [],
		];
		foreach (UtmTable::getCodeList() as $code)
		{
			$values[self::PREFIX . $code] = null;
		}

		return $values;
	}

	/**
	 * @param array{ID: int, SOURCE_ID: int} $trace
	 * @param array<string, mixed> $fields Requested trace fields with their empty values.
	 * @return array<string, mixed>
	 */
	private static function loadTraceValues(array $trace, array $fields): array
	{
		$values = [];

		if (array_key_exists(self::SOURCE_NAME, $fields) && $trace['SOURCE_ID'] > 0)
		{
			// Without the filter by ACTIVE: an archived source keeps its name.
			$source = Tracking\Internals\SourceTable::getRow([
				'select' => ['NAME'],
				'filter' => ['=ID' => $trace['SOURCE_ID']],
			]);
			$name = (string)($source['NAME'] ?? '');
			$values[self::SOURCE_NAME] = $name !== '' ? $name : null;
		}

		$utmFields = array_diff_key($fields, [self::SOURCE_NAME => true, self::PAGES => true, self::CHANNELS => true]);
		if (array_key_exists(self::PAGES, $fields) || !empty($utmFields))
		{
			$row = Tracking\Internals\TraceTable::getRow([
				'select' => ['PAGES_RAW', 'TAGS_RAW'],
				'filter' => ['=ID' => $trace['ID']],
			]);
			if (array_key_exists(self::PAGES, $fields))
			{
				$values[self::PAGES] = self::getPageUrls($row['PAGES_RAW'] ?? null);
			}
			$tags = is_array($row['TAGS_RAW'] ?? null) ? $row['TAGS_RAW'] : [];
			foreach (array_keys($utmFields) as $fieldId)
			{
				$tag = $tags[mb_substr($fieldId, mb_strlen(self::PREFIX))] ?? null;
				$values[$fieldId] = is_scalar($tag) && (string)$tag !== '' ? (string)$tag : null;
			}
		}

		if (array_key_exists(self::CHANNELS, $fields))
		{
			$names = [];
			/** @var Tracking\Channel\Base $channel */
			foreach (Tracking\Channel\Factory::createCollection($trace['ID']) as $channel)
			{
				$names[] = (string)$channel->getName();
			}
			$values[self::CHANNELS] = $names;
		}

		return $values;
	}

	/**
	 * @return string[]
	 */
	private static function getPageUrls(mixed $pages): array
	{
		if (!is_array($pages))
		{
			return [];
		}

		$urls = [];
		foreach ($pages as $page)
		{
			$url = is_array($page) && is_scalar($page['URL'] ?? null) ? (string)$page['URL'] : '';
			if ($url !== '')
			{
				$urls[] = $url;
			}
		}

		return $urls;
	}

	private static function loadPath(int $entityTypeId, int $entityId): ?string
	{
		$lines = [];
		foreach (Tracking\Entity::getCardPaths($entityTypeId, $entityId) as $path)
		{
			$names = array_filter(
				array_map(static fn(array $item): string => (string)($item['NAME'] ?? ''), $path),
				static fn(string $name): bool => $name !== '',
			);
			if (!empty($names))
			{
				$lines[] = implode(self::PATH_ITEM_SEPARATOR, $names);
			}
		}

		return empty($lines) ? null : implode("\n", $lines);
	}
}
