<?php

namespace Bitrix\Superset\Internal\Services;


/**
 * Chart data export rights the portal passes to Superset in the guest token and in the login JWT.
 *
 * Shapes, one of:
 * - ['axis' => false] - the table permission axis is off;
 * - ['axis' => true, 'no_export' => [codes]] - tables the employee may view but not export;
 * - ['axis' => true, 'export' => [codes]] - tables the employee may export.
 *
 * Superset refuses any other shape, so a malformed value is rejected here instead of producing a token
 * Superset would not accept.
 */
final class ExportRightsNormalizer
{
	public const MAX_TABLE_CODES = 2000;

	/** The same bound as Superset applies: the login JWT travels in an address, the guest token in a header. */
	public const MAX_ENCODED_LENGTH = 3072;

	/**
	 * @return array|null The rights ready to be encoded as a JSON object, null for an invalid value.
	 */
	public static function normalize(array $rights): ?array
	{
		$axis = $rights['axis'] ?? null;
		if (!is_bool($axis))
		{
			return null;
		}

		if ($axis === false)
		{
			return count($rights) === 1 ? ['axis' => false] : null;
		}

		$keys = array_diff(array_keys($rights), ['axis']);
		if (count($keys) !== 1)
		{
			return null;
		}

		$key = reset($keys);
		if (!in_array($key, ['no_export', 'export'], true))
		{
			return null;
		}

		$codes = $rights[$key];
		if (!is_array($codes) || !array_is_list($codes) || count($codes) > self::MAX_TABLE_CODES)
		{
			return null;
		}

		foreach ($codes as $code)
		{
			if (!is_string($code) || $code === '')
			{
				return null;
			}
		}

		$rights = ['axis' => true, $key => $codes];

		return self::getEncodedLength($rights) <= self::MAX_ENCODED_LENGTH ? $rights : null;
	}

	/**
	 * Length of the rights encoded the way Superset measures them (simplejson defaults: unicode as \uXXXX,
	 * slashes and HTML characters as is), so the two sides agree near the limit.
	 */
	public static function getEncodedLength(array $rights): int
	{
		return strlen((string)json_encode($rights, JSON_UNESCAPED_SLASHES));
	}
}
