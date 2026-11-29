<?php

namespace Bitrix\BIConnector\Access\Table;

/**
 * Builds the chart data export rights the portal passes to Superset, from the table codes an employee may view
 * and may export.
 *
 * Shapes:
 * - ['axis' => true, 'no_export' => [codes]] - tables the employee may view but not export;
 * - ['axis' => true, 'export' => [codes]] - tables the employee may export.
 * The axis-off shape ['axis' => false] needs no codes and is given by ExportRightsService.
 *
 * The list of exportable tables goes whenever it fits into a token: a table it does not name, including one bound
 * to a group after the token was issued, is refused. Only when it does not fit - on a portal with hundreds of
 * exportable tables - the list of tables viewed without export goes instead. That one lets a table it does not
 * name through, which is safe for a table without view (Trino refuses it on the very query that builds the file)
 * and leaves a table bound to a group with view and without export exportable until the token is reissued.
 */
final class ExportRights
{
	/** Superset refuses a longer list, so no rights are passed at all then. */
	public const MAX_TABLE_CODES = 2000;

	/**
	 * Upper bound of the encoded rights, the same as Superset applies: the login JWT travels in the address of
	 * the sign-in and the guest token in a request header, and both are refused by proxies past 8 KB.
	 */
	public const MAX_ENCODED_LENGTH = 3072;

	/**
	 * @param array|null $viewCodes Codes of the tables the employee may view; null when they are unknown.
	 * @param array|null $exportCodes Codes of the tables the employee may export; null when they are unknown.
	 * @return array|null Null when the codes are unknown or the rights do not fit into a token:
	 *         without rights Superset shows no export at all.
	 */
	public static function build(?array $viewCodes, ?array $exportCodes): ?array
	{
		if ($viewCodes === null || $exportCodes === null)
		{
			return null;
		}

		$exportCodes = self::normalizeCodes($exportCodes);
		$deniedCodes = self::normalizeCodes(array_diff(self::normalizeCodes($viewCodes), $exportCodes));

		foreach ([['axis' => true, 'export' => $exportCodes], ['axis' => true, 'no_export' => $deniedCodes]] as $rights)
		{
			if (self::fitsIntoToken($rights))
			{
				return $rights;
			}
		}

		return null;
	}

	private static function fitsIntoToken(array $rights): bool
	{
		$codes = $rights['no_export'] ?? $rights['export'] ?? [];
		if (count($codes) > self::MAX_TABLE_CODES)
		{
			return false;
		}

		return self::getEncodedLength($rights) <= self::MAX_ENCODED_LENGTH;
	}

	/**
	 * Length of the rights encoded the way Superset measures them (simplejson defaults: unicode as \uXXXX,
	 * slashes and HTML characters as is). Json::encode() keeps unicode raw and escapes HTML characters, so its
	 * length would let the two sides disagree near the limit, and Superset would refuse the whole token.
	 */
	public static function getEncodedLength(array $rights): int
	{
		return strlen((string)json_encode($rights, JSON_UNESCAPED_SLASHES));
	}

	/**
	 * @return list<string> Unique non-empty codes in lower case and in a stable order: Superset compares them
	 *         with the lower-case codes of the tables of a chart.
	 */
	private static function normalizeCodes(array $codes): array
	{
		$codes = array_unique(array_filter(
			array_map(static fn($code): string => strtolower((string)$code), $codes),
			static fn(string $code): bool => $code !== '',
		));
		sort($codes, SORT_STRING);

		return array_values($codes);
	}
}
