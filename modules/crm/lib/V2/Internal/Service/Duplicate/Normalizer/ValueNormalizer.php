<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Normalizer;

final class ValueNormalizer
{
	public const TYPE_PHONE = 'phone';
	public const TYPE_EMAIL = 'email';
	public const TYPE_REQUISITE = 'requisite';

	// A field pointing at another CRM record. Deliberately absent from the match below: the value
	// is that record's identifier, and an identifier has no formatting to fold. The type travels to
	// the client anyway, which needs it to explain why such a field offers a single level.
	public const TYPE_LINK = 'link';

	public static function normalize(string $value, string $fieldType, ?int $maxOriginalLength = null): string
	{
		if ($maxOriginalLength !== null && mb_strlen($value, 'UTF-8') > $maxOriginalLength)
		{
			return $value;
		}

		$value = trim($value);
		if ($value === '')
		{
			return '';
		}

		return match ($fieldType)
		{
			self::TYPE_PHONE => self::normalizePhone($value),
			self::TYPE_EMAIL => mb_strtolower($value),
			self::TYPE_REQUISITE => self::normalizeRequisite($value),
			default => self::normalizeGeneric($value),
		};
	}

	// The recipe of \Bitrix\Crm\Integrity\DuplicateCommunicationCriterion::normalizePhone(),
	// reproduced here on purpose: that subsystem must not be called or changed by this feature.
	private static function normalizePhone(string $value): string
	{
		$normalized = \NormalizePhone($value, 1);
		if ($normalized === false || (string)$normalized === '')
		{
			$normalized = preg_replace('/[^0-9#*,;]/', '', $value) ?? '';
		}

		$withoutExtension = preg_replace('/(\d+)([;#]*)([\d,]*)/', '$1', (string)$normalized);

		return is_string($withoutExtension) ? $withoutExtension : '';
	}

	/**
	 * The recipe of \Bitrix\Crm\Integrity\DuplicateRequisiteCriterion::prepareCode(): every
	 * requisite number this feature searches by (INN, KPP, OGRN) is a run of digits, and
	 * formatting differences — spaces, dashes, grouping — must not split one requisite into two
	 * search buckets. Reproduced here on purpose, not called: that subsystem must not be called
	 * or changed by this feature.
	 */
	private static function normalizeRequisite(string $value): string
	{
		return preg_replace('/\D+/', '', $value) ?? '';
	}

	private static function normalizeGeneric(string $value): string
	{
		return Unicode18Normalizer::normalize($value);
	}
}

