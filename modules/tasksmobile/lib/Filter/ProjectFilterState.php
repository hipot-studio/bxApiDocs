<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

use Bitrix\Main\Config\Feature;
use Bitrix\Mobile\Filter\AppliedFilterPointer;
use Bitrix\Mobile\Filter\FilterRequest;
use Bitrix\Mobile\Filter\SavedFilterStorage;
use Bitrix\Socialnetwork\Component\WorkgroupList;
use Bitrix\TasksMobile\Public\Feature\UnifiedFiltersFlag;

/**
 * Under which filter a request for a project list is answered.
 *
 * The unified filter names no preset while it has not read the state of the list: the client sends
 * its payload from the first request of a screen, before the dictionary of the filter arrives (see
 * FilterRequest::usesStoredFilter). The list is then shown under the filter the storage shared with
 * the web holds - the list the web shows on the same screen - instead of every project the user can
 * see. Without this the screen has to wait for its dictionary before it may ask for the list, and
 * that wait is what pulls the whole drawer into the start of the screen.
 *
 * The task list answers the same question in TaskProvider::isFilterStateUnread(). Here the answer is
 * a pointer and not a filter, because the presets of a project list are resolved by the provider of
 * the list itself (Tasks\Internals\Project\Provider::getQueryWithFilter): the pointer may name the
 * temporary preset - a condition applied in the web without saving - and that one is stored among
 * the presets, so naming it is enough.
 */
final class ProjectFilterState
{
	/**
	 * Keys of a list request that are mechanisms of the list and not values of its filter: the counter
	 * belongs to the list menu, and ID addresses named projects (the list of a pull update). They are
	 * answered whatever the filter says, so the flag of the module does not weigh them.
	 */
	private const MECHANISM_KEYS = ['COUNTERS', 'ID'];

	/**
	 * @param string $mode of the list, WorkgroupList::MODE_*
	 * @param array $filter conditions of the request, as the list action receives them
	 */
	public static function resolvePresetId(string $mode, int $userId, string $presetId, array $filter): string
	{
		if (!self::usesStoredFilter($presetId, $filter))
		{
			return $presetId;
		}

		$listType = self::resolveListType($mode);
		if ($listType === null)
		{
			return $presetId;
		}

		// the same context the drawer of the filter is served from, so the list and the form of the
		// filter are read out of one storage
		$options = TaskListContext::make($listType, 0, $userId)->getOptions();

		return (string)$options->getCurrentFilterId();
	}

	/**
	 * Remembers the filter the client named as the current one of the list, in the storage shared with
	 * the web. The read half of the same request is answered by that pointer (resolvePresetId), so a
	 * filter applied and never written is a filter the next request of the screen knows nothing about.
	 *
	 * Only where the unified filter is on: the legacy client always names a preset - the screen falls
	 * back to its default one - and moving the pointer for it would decide for the web list what the
	 * user never chose on the phone.
	 *
	 * @param string $mode of the list, WorkgroupList::MODE_*
	 * @param string $presetId as the client names it
	 * @param array $tmpFields values of the form, in the vocabulary of the web filter
	 */
	public static function rememberApplied(string $mode, int $userId, string $presetId, array $tmpFields): void
	{
		if (!self::movesPointer($presetId))
		{
			return;
		}

		$listType = self::resolveListType($mode);
		if ($listType === null)
		{
			return;
		}

		// the same context the drawer of the filter is served from, so the list, the form of the filter
		// and the pointer they share are read and written through one storage
		$options = TaskListContext::make($listType, 0, $userId)->getOptions();

		(AppliedFilterPointer::forList($options))->remember($presetId, $tmpFields);
	}

	/**
	 * Whether a request moves the pointer of the list at all. Asked before the storage of the list is
	 * reached for: `AppliedFilterPointer::remember()` ends at once for a screen that has read no state,
	 * while the context behind the storage carries the filter of the list and the options of its
	 * presets - built for an answer nobody writes, and built a second time by the read half of the
	 * same request (resolvePresetId). An empty id is the initial load of a screen and every page after
	 * it, so that is the whole of a list until its drawer is opened.
	 */
	public static function movesPointer(string $presetId): bool
	{
		return $presetId !== '' && self::isUnifiedFilterEnabled();
	}

	/**
	 * Values of the form the list may be narrowed by. Only a unified client sends them, and it goes on
	 * sending them for a while after the flag of the portal is switched off: the value of the flag is
	 * mirrored on the device, so a screen already built keeps the mode it started in. A portal with the
	 * filter off shows the list the way it did before the filter existed - the values narrow nothing
	 * and the list is read under the preset the request names.
	 */
	public static function resolveFieldValues(array $tmpFields): array
	{
		return FilterRequest::usesFilterValues($tmpFields !== [], self::isUnifiedFilterEnabled())
			? $tmpFields
			: [];
	}

	/**
	 * The legacy filter always names a preset (the screen falls back to its default one), so a request
	 * naming none and carrying no conditions belongs to a unified client that has read nothing yet.
	 * A cleared filter is a different answer and says so: the drawer sends `default_filter`.
	 */
	private static function usesStoredFilter(string $presetId, array $filter): bool
	{
		return FilterRequest::usesStoredFilter($presetId, self::isUnifiedFilterEnabled())
			&& !self::hasConditions($filter);
	}

	private static function isUnifiedFilterEnabled(): bool
	{
		return Feature::isEnabled(UnifiedFiltersFlag::class);
	}

	/**
	 * Whether the request names a filter of its own. Every condition of a project list travels as a
	 * value of the query filter, whoever set it, so the question is answered over the request and not
	 * over the client that sent it.
	 *
	 * The search string is not such a condition: it is merged over the values of the filter the list is
	 * under (FilterRequest::buildSearchFilter) and narrows that filter instead of replacing it. The
	 * magnifier works before the drawer of the screen is loaded, and counting its string here answered
	 * that search over every project the user can see - while the same string typed after the drawer had
	 * arrived answered over the stored filter.
	 */
	public static function hasConditions(array $filter): bool
	{
		foreach ($filter as $key => $value)
		{
			if (self::isMechanismKey((string)$key) || (string)$key === SavedFilterStorage::SEARCH_FIELD)
			{
				continue;
			}

			if ($value !== '' && $value !== null && $value !== [])
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Values of the form the request carries, told apart from the mechanisms of the list. The search
	 * string is one of them: the storage keeps it beside the fields, in the vocabulary of the web form,
	 * and that is the vocabulary the pointer of the applied filter is written in
	 * (AppliedFilterPointer::remember).
	 *
	 * @param array $filter conditions of the request, as the list action receives them
	 */
	public static function extractFormValues(array $filter): array
	{
		$values = [];
		foreach ($filter as $key => $value)
		{
			if (!self::isMechanismKey((string)$key))
			{
				$values[$key] = $value;
			}
		}

		return $values;
	}

	/**
	 * Conditions the list is read under, once the flag of the module has been weighed: the values of the
	 * form are answered only where the unified filter is on (resolveFieldValues), while the mechanisms
	 * of the list and the search string are answered always - the menu of the list and the magnifier
	 * both worked before the filter existed, and a portal that switched it off keeps them working.
	 *
	 * @param array $filter conditions of the request, as the list action receives them
	 */
	public static function resolveRequestFilter(array $filter): array
	{
		$formValues = self::resolveFieldValues(self::extractFormValues($filter));

		$resolved = [];
		foreach ($filter as $key => $value)
		{
			$isAnswered = self::isMechanismKey((string)$key)
				|| (string)$key === SavedFilterStorage::SEARCH_FIELD
				|| array_key_exists($key, $formValues);

			if ($isAnswered)
			{
				$resolved[$key] = $value;
			}
		}

		return $resolved;
	}

	private static function isMechanismKey(string $key): bool
	{
		return in_array($key, self::MECHANISM_KEYS, true);
	}

	private static function resolveListType(string $mode): ?ListType
	{
		return match ($mode)
		{
			WorkgroupList::MODE_TASKS_PROJECT => ListType::Projects,
			WorkgroupList::MODE_TASKS_SCRUM => ListType::Scrum,
			default => null,
		};
	}
}
