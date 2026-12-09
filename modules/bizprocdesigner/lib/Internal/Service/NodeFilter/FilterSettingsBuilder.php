<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\NodeFilter;

use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterMetadataProvider;

/**
 * The record of one node filter in the FilterSettings property of the host node, built from the data of the
 * filter backing activity the form writes.
 */
final class FilterSettingsBuilder
{
	/**
	 * @param string $fallbackId Id of the filter whose backing activity carries no name: the id of its
	 *     construction.
	 * @param string|null $previousFilterId Filter the record takes its source from unless it draws on an
	 *     external source.
	 * @return array|null Null when the activity data is not of a filter backing activity.
	 */
	public function build(array $activityData, string $fallbackId, ?string $previousFilterId): ?array
	{
		$activityType = (string)($activityData['Type'] ?? '');
		if (!self::isNodeFilterBackingActivity($activityType))
		{
			return null;
		}

		$properties = is_array($activityData['Properties'] ?? null) ? $activityData['Properties'] : [];
		$conditions = is_array($properties['DynamicFilterFields'] ?? null)
			? $properties['DynamicFilterFields']
			: ['items' => []];
		$filterId = is_string($activityData['Name'] ?? null) && $activityData['Name'] !== ''
			? $activityData['Name']
			: $fallbackId;

		$externalSourceKey = self::extractExternalSourceKey($properties);
		$isChained = $previousFilterId && $externalSourceKey === '';

		$filterSettings = [
			'id' => $filterId,
			'targetEntityTypeId' => (int)($properties['DynamicTypeId'] ?? 0),
			// An external source is resolved from the root document of the node alone, so it takes no
			// preceding filter as its source however late in the rule it stands.
			'sourceMode' => $isChained ? 'filter' : 'workflow',
			'conditions' => $conditions,
		];

		if ($externalSourceKey !== '')
		{
			$filterSettings['targetEntityKey'] = $externalSourceKey;
		}

		if ($isChained)
		{
			$filterSettings['sourceFilterId'] = $previousFilterId;
		}

		return $filterSettings;
	}

	public static function isNodeFilterBackingActivity(string $type): bool
	{
		if ($type === '')
		{
			return false;
		}

		if (!\CBPRuntime::getRuntime()->includeActivityFile($type))
		{
			return false;
		}

		return is_subclass_of('CBP' . $type, NodeFilterMetadataProvider::class, true);
	}

	/**
	 * Key of a source outside CRM, as the filter card writes it. A numeric key names a CRM entity type
	 * and travels in `targetEntityTypeId` alone, the way settings saved before the key existed do.
	 */
	private static function extractExternalSourceKey(array $properties): string
	{
		$key = is_string($properties['DynamicEntityKey'] ?? null)
			? trim($properties['DynamicEntityKey'])
			: ''
		;

		return is_numeric($key) ? '' : $key;
	}
}
