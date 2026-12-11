<?php

namespace Bitrix\BIConnector\DataSource;

/**
 * Optional key of a field description (`FIELDS[code]`) that names the entity the field value identifies.
 *
 * A field with the key holds the ID of one entity of the given type, so BI can render the value as a link
 * to the entity card. The key is not read by FieldDto, so it changes neither the data output nor `?desc`.
 */
final class FieldEntity
{
	public const KEY = 'ENTITY_TYPE';

	public const DEAL = 'deal';
	public const LEAD = 'lead';
	public const CONTACT = 'contact';
	public const COMPANY = 'company';
	public const QUOTE = 'quote';
	public const USER = 'user';

	private const DYNAMIC_PREFIX = 'dynamic:';

	private const STATIC_TYPES = [
		self::DEAL,
		self::LEAD,
		self::CONTACT,
		self::COMPANY,
		self::QUOTE,
		self::USER,
	];

	/**
	 * Returns the entity type of a smart process item, for example `dynamic:1032`.
	 *
	 * @param int $entityTypeId CRM entity type ID of the smart process.
	 *
	 * @return string
	 */
	public static function dynamic(int $entityTypeId): string
	{
		return self::DYNAMIC_PREFIX . $entityTypeId;
	}

	/**
	 * Checks that the string is a known entity type or a smart process type with a positive ID.
	 *
	 * @param string $type Entity type.
	 *
	 * @return bool
	 */
	public static function isValid(string $type): bool
	{
		if (in_array($type, self::STATIC_TYPES, true))
		{
			return true;
		}

		return preg_match('/^' . self::DYNAMIC_PREFIX . '[1-9]\d*$/', $type) === 1;
	}
}
