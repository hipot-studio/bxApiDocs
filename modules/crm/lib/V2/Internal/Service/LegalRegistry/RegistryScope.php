<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\LegalRegistry;

final class RegistryScope
{
	private const ID_FIELDS = ['subjectId', 'documentId', 'versionId', 'sourceId', 'formId'];
	private const OTHER_FIELDS = ['subjectTypeId', 'status', 'context', 'dateFrom', 'dateTo'];

	/** Returns an allowlisted scope with UTC ISO8601 date boundaries. */
	public static function normalize(array $input): array
	{
		$scope = [];
		foreach ($input as $key => $value)
		{
			if (in_array($key, self::ID_FIELDS, true))
			{
				$value = self::normalizeId($value);
			}
			elseif (!in_array($key, self::OTHER_FIELDS, true))
			{
				throw new \InvalidArgumentException('INVALID_PAYLOAD');
			}
			elseif ($key === 'subjectTypeId')
			{
				$value = self::normalizeId($value);
				if (!in_array($value, [1, 3], true) || !array_key_exists('subjectId', $input))
				{
					throw new \InvalidArgumentException('INVALID_PAYLOAD');
				}
			}
			elseif ($key === 'status')
			{
				if (!in_array($value, ['accepted', 'expired', 'revoked'], true))
				{
					throw new \InvalidArgumentException('INVALID_PAYLOAD');
				}
			}
			elseif ($key === 'context')
			{
				if ($value !== 'crm_form')
				{
					throw new \InvalidArgumentException('INVALID_PAYLOAD');
				}
			}
			else
			{
				$value = self::normalizeDate($value);
			}
			$scope[$key] = $value;
		}
		if (isset($scope['dateFrom'], $scope['dateTo']) && $scope['dateFrom'] >= $scope['dateTo'])
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		ksort($scope);

		return $scope;
	}

	private static function normalizeId(mixed $value): int
	{
		if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1)
		{
			$value = ltrim($value, '0');
			if ($value === '' || strlen($value) > 10)
			{
				throw new \InvalidArgumentException('INVALID_PAYLOAD');
			}
			$value = (int)$value;
		}
		if (!is_int($value) || $value <= 0 || $value > 2147483647)
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}

		return $value;
	}

	private static function normalizeDate(mixed $value): string
	{
		if (!is_string($value) || preg_match(
			'/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D',
			$value,
		) !== 1)
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		try
		{
			$date = new \DateTimeImmutable($value);
		}
		catch (\Exception)
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$errors = \DateTimeImmutable::getLastErrors();
		if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}

		return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
	}
}
