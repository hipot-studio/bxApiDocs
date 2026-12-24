<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Conversation;

use Bitrix\Mail\Helper\Message\Loader\MessageFilter;
use Bitrix\Mail\Helper\Label\LabelsFeature;

/**
 * Raw grid filter of a conversation request.
 *
 * The grid, its counters and the marks of an expanded row read the very same fields through the very
 * same builder, so one search selects one set of messages everywhere it is reported.
 */
final class ConversationFilter
{
	/**
	 * Raw grid filter keys a conversation request understands. Anything else is dropped instead of
	 * being handed to the query builder: the filter arrives from the client.
	 */
	public const SUPPORTED_KEYS = [
		'FILTER_APPLIED',
		'DIR',
		'MD5_DIRS',
		'EXCLUDE_MD5_DIRS',
		'BIND',
		'ATTACHMENTS',
		'IS_SEEN',
		'IS_FAVORITE',
		'LABEL_ID',
		'DATE_from',
		'DATE_to',
		'FIND',
	];

	/** Keys that only describe the folders of the context; a service resolves those itself. */
	public const CONTEXT_KEYS = ['FILTER_APPLIED', 'DIR', 'MD5_DIRS', 'EXCLUDE_MD5_DIRS'];

	/** Fields that belong to the request context or UI preset state but do not narrow the search. */
	public const IGNORED_KEYS = [
		'MAILBOX_IDS',
		'DATE_datesel',
		'DATE_days',
		'DATE_month',
		'DATE_quarter',
		'DATE_year',
	];

	// Saved-filter preset metadata does not narrow the query.
	public const SCREEN_STATE_KEYS = ['PRESET_ID', 'FILTER_ID'];

	/**
	 * ORM filter of the current search, or null when the request narrows nothing beyond its folders.
	 *
	 * @param string[] $dirMd5List folders the search is evaluated over
	 */
	public static function forSearch(int $mailboxId, int $userId, array $filter, array $dirMd5List): ?array
	{
		$userFields = self::searchFields($filter);
		if ($userFields === [])
		{
			return null;
		}

		$labelId = is_scalar($userFields['LABEL_ID'] ?? null) ? (int)$userFields['LABEL_ID'] : 0;
		unset($userFields['LABEL_ID']);
		$messageFilter = new MessageFilter([$mailboxId], $userFields, false, $userId);
		if ($labelId > 0 && LabelsFeature::isEnabled())
		{
			// The service already resolved the folders, including an explicitly chosen spam or trash.
			$messageFilter->addLabel($labelId, $userId, excludeSpamAndTrash: false);
		}

		$ormFilter = $messageFilter->getArray();
		$ormFilter['@MESSAGE_UID.DIR_MD5'] = $dirMd5List;
		$ormFilter['!=MESSAGE_UID.INTERNALDATE'] = null;

		return $ormFilter;
	}

	public static function narrowsSearch(array $filter): bool
	{
		return self::searchFields(self::supportedOnly($filter)) !== [];
	}

	private static function searchFields(array $filter): array
	{
		return array_filter(
			array_diff_key($filter, array_flip(array_merge(self::CONTEXT_KEYS, self::IGNORED_KEYS))),
			static fn(mixed $value): bool => !self::isEmptyValue($value),
		);
	}

	private static function isEmptyValue(mixed $value): bool
	{
		return $value === '' || $value === null || $value === [];
	}

	/**
	 * Fields of the filter no conversation request understands.
	 *
	 * @return string[]
	 */
	public static function unsupportedKeys(array $filter): array
	{
		return array_values(array_diff(array_keys($filter), self::SUPPORTED_KEYS, self::IGNORED_KEYS));
	}

	/** The filter without the fields no conversation request understands. */
	public static function supportedOnly(array $filter): array
	{
		return array_intersect_key(
			$filter,
			array_flip(array_merge(self::SUPPORTED_KEYS, self::IGNORED_KEYS)),
		);
	}

	// Unsupported filter fields require a plain-list fallback; silently dropping them would widen the results.
	public static function fromScreen(array $filter): ?array
	{
		$narrowing = array_filter(
			array_diff_key($filter, array_flip(self::SCREEN_STATE_KEYS)),
			static fn(mixed $value): bool => !self::isEmptyValue($value),
		);

		return self::unsupportedKeys($narrowing) === [] ? self::supportedOnly($filter) : null;
	}
}
