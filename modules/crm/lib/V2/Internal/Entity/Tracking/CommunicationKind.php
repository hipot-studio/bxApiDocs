<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Tracking;

use Bitrix\Crm\Communication\Normalizer;
use Bitrix\Crm\Communication\Type;
use Bitrix\Crm\Communication\Validator;
use Bitrix\Crm\Tracking\Internals\SourceFieldTable;

/**
 * The kind of a value of the pool and of the distribution: a phone number for the calls or an email for the mail.
 *
 * A value is normalized and checked as the screen of the pool does it before it writes the value: a number is
 * brought to E.164 where it can be parsed, an email is trimmed and lowered.
 *
 * @internal
 */
enum CommunicationKind: string
{
	case Phone = 'phone';
	case Email = 'email';

	/** The type of the communication, as the pool table stores it in TYPE_ID. */
	public function typeId(): int
	{
		return match ($this)
		{
			self::Phone => Type::PHONE,
			self::Email => Type::EMAIL,
		};
	}

	/** The code of the field of a source the values of the kind are distributed to. */
	public function fieldCode(): string
	{
		return match ($this)
		{
			self::Phone => SourceFieldTable::FIELD_PHONE,
			self::Email => SourceFieldTable::FIELD_EMAIL,
		};
	}

	/**
	 * @return string the value as the pool stores it; an empty one for an empty value
	 */
	public function normalize(string $value): string
	{
		return (string)Normalizer::normalize($value, $this->typeId());
	}

	/**
	 * Whether a value after {@see self::normalize()} is one the pool takes.
	 */
	public function isValid(string $value): bool
	{
		return (bool)Validator::validate($value, $this->typeId());
	}
}
