<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

use Bitrix\Main\Config\Feature;
use Bitrix\Mobile\Filter\FilterRequest;
use Bitrix\Mobile\Filter\SavedFilterStorage;
use Bitrix\TasksMobile\Public\Feature\UnifiedFiltersFlag;
use Bitrix\TasksMobile\Dto\TaskFilterValues;

/**
 * Under which filter a request for a task list is answered: by the values of the form it carries, by
 * the filter the storage shared with the web holds, or by the preset it names.
 *
 * The flag of the module decides it and not the shape of the request. Its value is mirrored on the
 * device, so a client goes on sending the payload of the unified filter for a while after the flag is
 * switched off - a screen already built keeps the mode it started in. A portal with the filter off
 * answers every request the way it did before the filter existed, whoever asks.
 *
 * The project list answers the same question in ProjectFilterState.
 */
final class TaskFilterState
{
	/**
	 * Whether the list is narrowed by the values of the form the request carries. The payload of a
	 * screen that has read nothing yet is not such a request, see isStateUnread().
	 */
	public static function usesFilterValues(?TaskFilterValues $values): bool
	{
		return FilterRequest::usesFilterValues($values !== null, self::isEnabled())
			&& !self::isStateUnread($values);
	}

	/**
	 * True while the unified filter has named neither a preset nor a value of its form: it sends its
	 * payload from the first request of a screen, before its dictionary arrives. The list then has
	 * to be shown under the filter the storage shared with the web holds - the list the web shows -
	 * instead of the "my tasks" default an empty payload otherwise falls back to.
	 *
	 * The search string is not such a value. The magnifier of a screen works before its drawer is
	 * loaded, and the stand-in of the filter sends the string it was given and nothing else
	 * (`field-filter/entry`, `getData()`), in both halves of the payload at once. Counted as an answer,
	 * that string fed the web filter a form holding the search alone - an empty form, that is the "my
	 * tasks" default - so the search of a list standing under a filter of the web answered over the
	 * tasks of the user instead. It narrows the stored filter and does not replace it, see
	 * searchFilter().
	 *
	 * A cleared filter is a different answer and says so: the drawer sends `default_filter`.
	 */
	public static function isStateUnread(?TaskFilterValues $values): bool
	{
		return $values !== null
			&& $values->currentFilterId === ''
			&& self::fieldsBesidesSearch($values) === []
			&& self::isEnabled();
	}

	/**
	 * The search string of the request as a condition of the list. A state that has not been read is
	 * answered by the stored filter, and this is what narrows it: merged over the values of that filter,
	 * the way the request of a loaded drawer carries the same string among its own values.
	 *
	 * Both halves of the payload are read: the stand-in of the filter materializes the string as the
	 * FIND field of the form as well, and a client that only fills `search` says the same thing.
	 */
	public static function searchFilter(?TaskFilterValues $values): array
	{
		if ($values === null)
		{
			return [];
		}

		$search = trim($values->search);
		if ($search === '')
		{
			$stored = ($values->tmpFields[SavedFilterStorage::SEARCH_FIELD] ?? '');
			$search = (is_scalar($stored) ? trim((string)$stored) : '');
		}

		return FilterRequest::buildSearchFilter(['search' => $search]);
	}

	/**
	 * Settings of the stored filter with the search of the request merged over their fields. The list of
	 * a state that has not been read is answered by the filter of the web (TaskProvider), and the string
	 * the user is typing narrows it - it does not replace it, and it wins over a search the preset was
	 * saved with.
	 *
	 * @param array $storedSettings settings of the filter as the storage shared with the web holds them
	 */
	public static function narrowStoredSettings(array $storedSettings, ?TaskFilterValues $values): array
	{
		$search = self::searchFilter($values);
		if ($search === [])
		{
			return $storedSettings;
		}

		$fields = ($storedSettings['fields'] ?? []);
		$storedSettings['fields'] = array_merge(is_array($fields) ? $fields : [], $search);

		return $storedSettings;
	}

	/**
	 * Values of the form except the search string: the string travels among them, but it is not what
	 * makes a payload an answer.
	 */
	private static function fieldsBesidesSearch(TaskFilterValues $values): array
	{
		$fields = $values->tmpFields;
		unset($fields[SavedFilterStorage::SEARCH_FIELD]);

		return $fields;
	}

	private static function isEnabled(): bool
	{
		return Feature::isEnabled(UnifiedFiltersFlag::class);
	}
}
