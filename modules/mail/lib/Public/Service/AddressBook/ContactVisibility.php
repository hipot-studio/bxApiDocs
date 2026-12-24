<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\AddressBook;

use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\Public\Features\AddressBookTouchesFeature;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DB\SqlExpression;

/**
 * The visibility rule of the personal address book for the list readers: a contact collected from incoming
 * mail stays hidden until the user touches it. Reads by an exact key (restoring the selected recipients,
 * avatars, the last recipients) do not use the rule. Without the feature flag nothing is hidden.
 */
final class ContactVisibility
{
	private const LIKE_ESCAPE_CHAR = '!';

	public static function isEnabled(): bool
	{
		return Feature::isEnabled(AddressBookTouchesFeature::class);
	}

	/**
	 * The filter of a list shown without a query. Once the history recalculation is finished and settled no contact
	 * is marked RECOUNTING or TOUCHED any more, and a single status lets the index (USER_ID, STATUS, ID) serve
	 * the lists of the latest contacts ordered by the id.
	 */
	public static function listFilter(): array
	{
		if (!self::isEnabled())
		{
			return [];
		}

		if (AddressBookTouchesFeature::isRecountSettled())
		{
			return ['=STATUS' => MailContactTable::STATUS_ACTIVE];
		}

		return ['@STATUS' => self::visibleStatuses()];
	}

	/**
	 * A contact the history recalculation is checking stays visible until the check hides it, and so does one
	 * touched while the recalculation runs.
	 *
	 * @return string[]
	 */
	public static function visibleStatuses(): array
	{
		return [
			MailContactTable::STATUS_ACTIVE,
			MailContactTable::STATUS_RECOUNTING,
			MailContactTable::STATUS_TOUCHED,
		];
	}

	/**
	 * The filter condition of a search: a match by name or by a part of the address finds only visible contacts,
	 * while the full address or its beginning finds a hidden one as well. An empty query gives the list filter.
	 * The result is a single condition to be added to the filter as an element.
	 */
	public static function searchFilter(string $query): array
	{
		$query = trim($query);
		if ($query === '')
		{
			return self::listFilter();
		}

		$visibleMatch = [
			'LOGIC' => 'OR',
			'%NAME' => $query,
			'%EMAIL' => $query,
		];

		if (!self::isEnabled())
		{
			return $visibleMatch;
		}

		return [
			'LOGIC' => 'OR',
			[
				'@STATUS' => self::visibleStatuses(),
				$visibleMatch,
			],
			// A substring operation with an expression compiles to "UPPER(EMAIL) like <expression> ESCAPE '!'",
			// a case-insensitive prefix match on both MySQL and PostgreSQL.
			'%EMAIL' => new SqlExpression('?s', self::escapeLike(mb_strtoupper($query)) . '%'),
		];
	}

	private static function escapeLike(string $value): string
	{
		$char = self::LIKE_ESCAPE_CHAR;

		return str_replace([$char, '_', '%'], [$char . $char, $char . '_', $char . '%'], $value);
	}
}
