<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User;

/**
 * The printable string of a value of the user field, as the legacy control shows it.
 */
class UserValuePrinter
{
	/**
	 * Brings a field value to the form the printable string is built from: a printable string ("Name [1]") is
	 * parsed back to tags, any other scalar becomes a one-element list.
	 *
	 * @param mixed $value Field value.
	 * @param array $documentType Document type.
	 * @return mixed Null, or a list of values.
	 */
	public function normalize(mixed $value, array $documentType): mixed
	{
		if ($value === null || is_array($value))
		{
			return $value;
		}

		if (self::isRawValue($value))
		{
			$errors = [];

			return \CBPHelper::usersStringToArray($value, $documentType, $errors);
		}

		return [$value];
	}

	/**
	 * The printable string of a value returned by {@see self::normalize()}.
	 *
	 * @param mixed $value Normalized field value.
	 * @param array $documentType Document type.
	 * @return string
	 */
	public function printNormalized(mixed $value, array $documentType): string
	{
		return \CBPHelper::usersArrayToString($value, null, $documentType);
	}

	/**
	 * The printable strings of several values, the users of all of them loaded in one query. A value that fails
	 * to print gets null; a failed load leaves null only to the values that name users.
	 *
	 * @param array $values Non-empty field values.
	 * @param array $documentType Document type.
	 * @return array<array-key, string|null> By the keys of $values.
	 */
	public function printValues(array $values, array $documentType): array
	{
		$texts = array_fill_keys(array_keys($values), null);
		$normalizedValues = [];
		foreach ($values as $key => $value)
		{
			try
			{
				$normalizedValues[$key] = $this->normalize($value, $documentType);
			}
			catch (\Throwable)
			{
			}
		}

		$userIds = array_map(self::extractUserIds(...), $normalizedValues);

		$isPrefetched = true;
		try
		{
			$this->prefetch(array_merge(...array_values($userIds)));
		}
		catch (\Throwable)
		{
			$isPrefetched = false;
		}

		foreach ($normalizedValues as $key => $normalizedValue)
		{
			if (!$isPrefetched && $userIds[$key])
			{
				continue;
			}

			try
			{
				$texts[$key] = $this->printNormalized($normalizedValue, $documentType);
			}
			catch (\Throwable)
			{
			}
		}

		return $texts;
	}

	/**
	 * @param int[] $userIds
	 */
	protected function prefetch(array $userIds): void
	{
		UserProvider::prefetch($userIds);
	}

	private static function isRawValue(mixed $value): bool
	{
		return (
			is_string($value)
			&& !is_numeric($value)
			&& strpos($value, 'user_') === false
			&& strpos($value, 'group_') === false
		);
	}

	/**
	 * @return int[]
	 */
	private static function extractUserIds(mixed $normalizedValue): array
	{
		$userIds = [];
		foreach (\CBPHelper::flatten($normalizedValue) as $item)
		{
			if (is_string($item) && preg_match('/^user_(\d+)/', $item, $matches))
			{
				$userIds[] = (int)$matches[1];
			}
		}

		return $userIds;
	}
}
