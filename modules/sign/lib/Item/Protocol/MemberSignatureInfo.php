<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Contract;

/**
 * Signing requisites of a single member as the service side has recorded them (API-02).
 *
 * Every field but the member uid is nullable on purpose: a missing date stays null and is never
 * replaced with the current moment.
 */
final class MemberSignatureInfo implements Contract\Item
{
	public function __construct(
		public readonly string $memberUid,
		public readonly ?string $certSerial = null,
		public readonly ?DateTime $certValidFrom = null,
		public readonly ?DateTime $certValidTo = null,
		public readonly ?string $procNumber = null,
		/**
		 * Dates of a power of attorney are calendar days in the form Y-m-d, and not moments: the document
		 * states a day, and a moment would be shifted into another day by the time zone of the reader.
		 */
		public readonly ?string $procDateStart = null,
		public readonly ?string $procDateEnd = null,
	)
	{
	}

	/**
	 * Dates are kept as timestamps so that the item survives a json round trip in the cache.
	 *
	 * @return array<string, int|string|null>
	 */
	public function toArray(): array
	{
		return [
			'memberUid' => $this->memberUid,
			'certSerial' => $this->certSerial,
			'certValidFrom' => $this->certValidFrom?->getTimestamp(),
			'certValidTo' => $this->certValidTo?->getTimestamp(),
			'procNumber' => $this->procNumber,
			'procDateStart' => $this->procDateStart,
			'procDateEnd' => $this->procDateEnd,
		];
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public static function fromArray(array $fields): ?self
	{
		$memberUid = $fields['memberUid'] ?? null;
		if (!is_string($memberUid) || $memberUid === '')
		{
			return null;
		}

		return new self(
			memberUid: $memberUid,
			certSerial: self::readString($fields['certSerial'] ?? null),
			certValidFrom: self::readDate($fields['certValidFrom'] ?? null),
			certValidTo: self::readDate($fields['certValidTo'] ?? null),
			procNumber: self::readString($fields['procNumber'] ?? null),
			procDateStart: self::readCalendarDate($fields['procDateStart'] ?? null),
			procDateEnd: self::readCalendarDate($fields['procDateEnd'] ?? null),
		);
	}

	private static function readString(mixed $value): ?string
	{
		return is_string($value) && $value !== '' ? $value : null;
	}

	private static function readDate(mixed $value): ?DateTime
	{
		return is_int($value) ? DateTime::createFromTimestamp($value) : null;
	}

	/**
	 * A cache written before these dates became calendar values holds a timestamp. Such a record is read as
	 * the day of that moment in the zone of the portal - the value was written as the midnight of that day.
	 */
	private static function readCalendarDate(mixed $value): ?string
	{
		if (is_int($value))
		{
			return date('Y-m-d', $value);
		}

		if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1)
		{
			return null;
		}

		return $value;
	}
}
