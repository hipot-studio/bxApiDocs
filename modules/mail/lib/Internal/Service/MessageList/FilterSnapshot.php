<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internals\MessageAccessTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectException;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Main\Web\Json;

/** Normalizes the controls of mail.client.message.list, without changing the user's saved preset. */
final class FilterSnapshot
{
	private const DEFAULT_DATE_VALUES = [
		'DATE_datesel' => '',
		'DATE_from' => '',
		'DATE_to' => '',
		'DATE_month' => '',
		'DATE_quarter' => '',
		'DATE_year' => '',
		'DATE_days' => '',
		'DATE_allow_year' => '',
	];
	private const CONTROL_NAMES = [
		'DIR', 'LABEL_ID', 'IS_SEEN', 'BIND', 'ATTACHMENTS', 'SENDER', 'RECIPIENT', 'FIND',
	];
	private const BIND_VALUES = [
		'',
		MessageAccessTable::ENTITY_TYPE_CRM_ACTIVITY,
		MessageAccessTable::ENTITY_TYPE_TASKS_TASK,
		MessageAccessTable::ENTITY_TYPE_IM_CHAT,
		MessageAccessTable::ENTITY_TYPE_BLOG_POST,
		MessageAccessTable::ENTITY_TYPE_CALENDAR_EVENT,
		MessageAccessTable::ENTITY_TYPE_NO_BIND,
	];

	/** Reads the controls that produced the rendered list, before the form can be edited. */
	public static function fromOptions(Options $options, array $appliedFilter): array
	{
		$fields = [];
		if (isset($appliedFilter['DATE_datesel']))
		{
			$presetId = $options->getCurrentFilterId();
			$values = array_replace(
				(array)($options->getFilterSettings($presetId)['fields'] ?? []),
				$options->getAdditionalPresetFields($presetId),
			);
			$fields = array_intersect_key($values, self::DEFAULT_DATE_VALUES);
		}
		foreach (self::CONTROL_NAMES as $name)
		{
			if (isset($appliedFilter[$name]))
			{
				$fields[$name] = $appliedFilter[$name];
			}
		}

		return array_filter($fields, static fn ($value): bool => is_string($value) || is_int($value));
	}

	public static function encodeForScreen(array $controls, bool $isAllMailMode): ?string
	{
		$snapshot = Json::encode((object)$controls);

		return self::decode($snapshot, $isAllMailMode) === null ? null : $snapshot;
	}

	public static function decode(string $snapshot, bool $isAllMailMode): ?array
	{
		$controls = json_decode($snapshot, false, 2);
		if (!$controls instanceof \stdClass)
		{
			return null;
		}

		$fields = self::DEFAULT_DATE_VALUES;
		foreach (get_object_vars($controls) as $name => $value)
		{
			if (!isset(self::DEFAULT_DATE_VALUES[$name]) && !in_array($name, self::CONTROL_NAMES, true))
			{
				return null;
			}

			if (!is_string($value) && !is_int($value))
			{
				return null;
			}

			$fields[$name] = (string)$value;
		}

		if (
			!in_array($fields['IS_SEEN'] ?? '', ['', 'Y', 'N'], true)
			|| !in_array($fields['ATTACHMENTS'] ?? '', ['', 'Y', 'N'], true)
			|| !in_array($fields['BIND'] ?? '', self::BIND_VALUES, true)
			|| !self::hasValidDateInputs($fields)
		)
		{
			return null;
		}

		if ($isAllMailMode)
		{
			unset($fields['DIR']);
		}
		if ($isAllMailMode || !Feature::isMessageAddressFilterAvailable())
		{
			unset($fields['SENDER'], $fields['RECIPIENT']);
		}

		try
		{
			$filter = Options::fetchFieldValuesFromFilterSettings(['fields' => $fields]);
		}
		catch (ArgumentException | ObjectException)
		{
			return null;
		}

		if ($filter !== [])
		{
			$filter['FILTER_APPLIED'] = true;
			$filter['FIND'] = $fields['FIND'] ?? '';
		}

		return $filter;
	}

	private static function hasValidDateInputs(array $fields): bool
	{
		foreach (['DATE_month' => 12, 'DATE_quarter' => 4, 'DATE_year' => 9999] as $field => $maximum)
		{
			$value = $fields[$field];
			if ($value !== '' && (!preg_match('/^\d{1,4}$/D', $value) || (int)$value < 1 || (int)$value > $maximum))
			{
				return false;
			}
		}

		return true;
	}
}
