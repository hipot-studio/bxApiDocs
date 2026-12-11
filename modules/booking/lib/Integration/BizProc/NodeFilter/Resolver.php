<?php

declare(strict_types=1);

namespace Bitrix\Booking\Integration\BizProc\NodeFilter;

use Bitrix\Bizproc\Automation\Engine\ConditionGroup;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Booking\Internals\Model\BookingTable;
use Bitrix\Main\DI\ServiceLocator;

final class Resolver
{
	public const ADDITIONAL_RESULT_DEAL = 'Deal';

	private const FILTER_SETTINGS_PROPERTY = 'FilterSettings';
	private const RESOLUTION_LIMIT = 150;
	private const RESOLUTION_ORDER = ['ID' => 'DESC'];

	/** Booking dates live in the table as unix timestamps, while the document publishes them as datetimes. */
	private const TIMESTAMP_COLUMNS = ['DATE_FROM', 'DATE_TO', 'DATE_MAX'];

	/**
	 * @return array<string, array{
	 *     documentId: array,
	 *     documentIds: list<array>,
	 *     entityIds: list<int>,
	 *     additional: array<string, array>,
	 * }>
	 */
	public static function resolveDocuments(\CBPActivity $activity): array
	{
		$resolved = [];

		foreach (self::getFilterSettings($activity) as $filter)
		{
			$result = self::resolveFilter($activity, $filter, $resolved);
			if ($result !== null)
			{
				$resolved[$filter['id']] = $result;
			}
		}

		return $resolved;
	}

	private static function getFilterSettings(\CBPActivity $activity): array
	{
		for ($current = $activity; $current !== null; $current = $current->parent)
		{
			$settings = $current->{self::FILTER_SETTINGS_PROPERTY} ?? null;
			if (is_array($settings) && $settings !== [])
			{
				return self::normalizeSettings($settings);
			}
		}

		return [];
	}

	/** @return list<array> */
	private static function normalizeSettings(array $settings): array
	{
		$normalized = [];

		foreach ($settings as $index => $filter)
		{
			$normalizedFilter = self::normalizeFilter($filter, (int)$index);
			if ($normalizedFilter !== null && !isset($normalized[$normalizedFilter['id']]))
			{
				$normalized[$normalizedFilter['id']] = $normalizedFilter;
			}
		}

		foreach ($normalized as $id => $filter)
		{
			if ($filter['sourceMode'] === 'filter' && !isset($normalized[$filter['sourceFilterId']]))
			{
				unset($normalized[$id]);
			}
		}

		return array_values($normalized);
	}

	private static function normalizeFilter(mixed $filter, int $index): ?array
	{
		if (!is_array($filter))
		{
			return null;
		}

		$sourceMode = (string)($filter['sourceMode'] ?? 'workflow');
		$sourceFilterId = trim((string)($filter['sourceFilterId'] ?? ''));

		if (!in_array($sourceMode, ['workflow', 'filter'], true))
		{
			return null;
		}

		if ($sourceMode === 'filter' && $sourceFilterId === '')
		{
			return null;
		}

		return [
			'id' => (string)($filter['id'] ?? ('filter_' . $index)),
			'sourceMode' => $sourceMode,
			'sourceFilterId' => $sourceFilterId,
			'conditions' => is_array($filter['conditions'] ?? null) ? $filter['conditions'] : ['items' => []],
		];
	}

	private static function resolveFilter(\CBPActivity $activity, array $filter, array $resolved): ?array
	{
		$candidateIds = self::resolveCandidateIds($activity, $filter, $resolved);
		if (is_array($candidateIds) && $candidateIds === [])
		{
			return null;
		}

		$queryFilter = ['=IS_DELETED' => 'N'];

		if (is_array($candidateIds))
		{
			$queryFilter['@ID'] = $candidateIds;
		}

		if (!empty($filter['conditions']['items']))
		{
			$queryFilter[] = self::getConditionsFilter($filter['conditions']);
		}

		$rows = BookingTable::getList([
			'select' => ['ID'],
			'filter' => $queryFilter,
			'limit' => self::RESOLUTION_LIMIT,
			'order' => self::RESOLUTION_ORDER,
		])->fetchAll();

		$entityIds = [];
		$documentIds = [];
		foreach ($rows as $row)
		{
			$bookingId = (int)($row['ID'] ?? 0);
			if ($bookingId > 0)
			{
				$entityIds[] = $bookingId;
				$documentIds[] = BookingDocument::getComplexId($bookingId);
			}
		}

		if ($entityIds === [])
		{
			return null;
		}

		return [
			'documentId' => $documentIds[0],
			'documentIds' => $documentIds,
			'entityIds' => $entityIds,
			'additional' => self::resolveAdditionalDocuments($entityIds[0]),
		];
	}

	/**
	 * The deal of the booking the filter publishes as its single result, so the pair reads as one booking.
	 *
	 * @return array<string, array>
	 */
	private static function resolveAdditionalDocuments(int $bookingId): array
	{
		$dealDocumentId = DealDocument::getDocumentIdByBooking($bookingId);

		return $dealDocumentId === null ? [] : [self::ADDITIONAL_RESULT_DEAL => $dealDocumentId];
	}

	private static function getConditionsFilter(array $conditions): array
	{
		$documentType = BookingDocument::getComplexType();

		$conditionGroup = new ConditionGroup($conditions);
		$conditionGroup->internalizeValues($documentType);

		$ormFilter = ServiceLocator::getInstance()
			->get('bizproc.service.activity.entityFilter')
			->getOrmFilter($conditionGroup, $documentType, $documentType)
		;

		return self::convertDateValuesToTimestamps($ormFilter);
	}

	/** The `in` operator keys a list of values by the column once, so the column carries down into the list. */
	private static function convertDateValuesToTimestamps(array $filter, bool $underTimestampColumn = false): array
	{
		foreach ($filter as $key => $value)
		{
			$isTimestampValue = $underTimestampColumn || (is_string($key) && self::isTimestampColumnKey($key));

			if (is_array($value))
			{
				$filter[$key] = self::convertDateValuesToTimestamps($value, $isTimestampValue);
			}
			elseif ($isTimestampValue && !\CBPHelper::isEmptyValue($value))
			{
				$filter[$key] = (int)\CBPHelper::makeTimestamp($value);
			}
		}

		return $filter;
	}

	private static function isTimestampColumnKey(string $key): bool
	{
		foreach (self::TIMESTAMP_COLUMNS as $column)
		{
			if (str_ends_with($key, $column))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Null means "every booking": only a filter with conditions of its own looks bookings up across the
	 * portal. Without conditions the filter narrows to the booking of the workflow, and a workflow that
	 * runs on another document has none - it selects nothing instead of the newest bookings of the portal.
	 */
	private static function resolveCandidateIds(\CBPActivity $activity, array $filter, array $resolved): ?array
	{
		if ($filter['sourceMode'] === 'filter')
		{
			return $resolved[$filter['sourceFilterId']]['entityIds'] ?? [];
		}

		if (!empty($filter['conditions']['items']))
		{
			return null;
		}

		$rootBookingId = self::extractBookingId($activity->getRootActivity()->getDocumentId());

		return $rootBookingId === null ? [] : [$rootBookingId];
	}

	private static function extractBookingId(mixed $documentId): ?int
	{
		if (!is_array($documentId) || ($documentId[0] ?? null) !== BookingDocument::MODULE_ID)
		{
			return null;
		}

		$id = (int)($documentId[2] ?? 0);

		return $id > 0 ? $id : null;
	}
}
