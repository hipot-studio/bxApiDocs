<?php

namespace Bitrix\Sign\Service\Providers;

use Bitrix\Fileman\UserField\Types\AddressType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Bitrix\Sign\Type\FieldType;

/**
 * The value an address user field takes on write: the JSON of an address of the location module.
 */
final class AddressFieldValue
{
	/**
	 * Identifier of the address the field of the entity already points to, so a write updates that
	 * address instead of creating one more.
	 */
	public static function getCurrentAddressId(string $entityId, string $fieldName, int $valueId): int
	{
		global $USER_FIELD_MANAGER;

		if (!Loader::includeModule('fileman'))
		{
			return 0;
		}

		$storedValue = $USER_FIELD_MANAGER->GetUserFieldValue(
			entity_id: $entityId,
			field_id: $fieldName,
			value_id: $valueId,
			LANG: LANGUAGE_ID,
		);
		if (!is_string($storedValue) || $storedValue === '')
		{
			return 0;
		}

		[, , $addressId] = AddressType::parseValue($storedValue);

		return (int)($addressId ?? 0);
	}

	/**
	 * @param array<string, mixed> $parts by the keys of FieldType::ADDRESS_SUBFIELD_MAP
	 *
	 * @return array<int, mixed> by the field types of the location module
	 */
	public static function convertKeysToLocationFormat(array $parts): array
	{
		$fieldCollection = [];
		foreach ($parts as $key => $part)
		{
			$fieldCollection[FieldType::ADDRESS_SUBFIELD_MAP[$key]] = $part;
		}

		return $fieldCollection;
	}

	/**
	 * @throws ArgumentException when the value can not be encoded, a value of broken bytes among them
	 */
	public static function build(array|string $fieldCollection, int $addressId): string
	{
		return Json::encode(
			[
				'id' => $addressId,
				'languageId' => LANGUAGE_ID,
				'latitude' => 0,
				'longitude' => 0,
				'fieldCollection' => $fieldCollection,
				'links' => [],
				'location' => null,
			],
			JSON_UNESCAPED_UNICODE,
		);
	}
}
