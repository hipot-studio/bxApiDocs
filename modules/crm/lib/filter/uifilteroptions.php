<?php

namespace Bitrix\Crm\Filter;

use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyListStateGuard;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

class UiFilterOptions extends \Bitrix\Main\UI\Filter\Options
{
	private ?EntityType $systemFieldEntityType = null;
	private ?array $systemFieldCategoryIds = null;
	private int $systemFieldReaderId = 0;
	private bool $isAnySystemFieldConditionDropped = false;

	/**
	 * Makes the values of the filter drop the conditions over the system fields closed to the reader
	 * (API-61): a preset saved before the field was closed keeps its condition on the disk and loses it
	 * here, where it is applied. Without this call the values are the ones the options hold.
	 *
	 * @param int[]|null $categoryIds the pipelines of the list; null - every pipeline of the entity type
	 */
	public function setSystemFieldContext(EntityType $entityType, ?array $categoryIds, int $readerId): static
	{
		$this->systemFieldEntityType = $entityType;
		$this->systemFieldCategoryIds = $categoryIds;
		$this->systemFieldReaderId = $readerId;

		return $this;
	}

	public function getFilter($sourceFields = [])
	{
		$value = self::removeServiceKeys(parent::getFilter($sourceFields));

		if ($this->systemFieldEntityType !== null && !empty($value))
		{
			$applied = ServiceLocator::getInstance()->get(LegacyListStateGuard::class)->applyToFilterValues(
				$value,
				$this->systemFieldEntityType,
				$this->systemFieldCategoryIds,
				$this->systemFieldReaderId,
			);
			if (count($applied) !== count($value))
			{
				$this->isAnySystemFieldConditionDropped = true;
			}
			$value = $applied;
		}

		return $value;
	}

	/**
	 * Whether a read of the filter has dropped a condition over a system field closed to the reader: the list
	 * then shows the reader fewer conditions applied than the filter they chose holds, and tells them so.
	 */
	public function isAnySystemFieldConditionDropped(): bool
	{
		return $this->isAnySystemFieldConditionDropped;
	}

	/**
	 * Drops internal filter directives from a filter array: raw SQL (__CONDITIONS,
	 * __JOINS), nested logic (__INNER_FILTER*) and the CHECK_PERMISSIONS / LOGIC
	 * switches. These are directives for CCrmEntityListBuilder, never user-saved fields.
	 *
	 * Consumers that strip a tab prefix off filter keys (e.g. crm.activity.list turns
	 * TAB_ACTIVITY___CONDITIONS into __CONDITIONS) must call this again AFTER stripping,
	 * because the prefixed form is not a service key yet when getFilter() runs.
	 */
	public static function removeServiceKeys(array $filter): array
	{
		foreach (array_keys($filter) as $key)
		{
			if (self::isServiceFilterKey((string)$key))
			{
				unset($filter[$key]);
			}
		}

		return $filter;
	}

	/**
	 * A key is a service directive when it starts with "__" (no real field or user field
	 * name does) or equals one of the standalone switches. Matching is intentionally exact
	 * for the switches: a user field may legitimately be named e.g. UF_CRM_LOGIC.
	 */
	public static function isServiceFilterKey(string $key): bool
	{
		if (str_starts_with($key, '__'))
		{
			return true;
		}

		$key = mb_strtoupper($key);

		return $key === 'LOGIC' || $key === 'CHECK_PERMISSIONS';
	}
}
