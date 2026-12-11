<?php

namespace Bitrix\Crm\Multifield;

use Bitrix\Crm\MessageSender\Channel\Correspondents\To;
use Bitrix\Crm\Multifield\Type\Im;

/**
 * Value types that the web entity card neither shows nor offers for selection.
 * The card form never sends such values back, so saving the card keeps them intact.
 */
final class EntityCardVisibility
{
	private const HIDDEN_VALUE_TYPES = [
		Im::ID => [Im::VALUE_TYPE_WHATSAPP_BSUID],
	];

	public static function isHidden(string $typeId, string $valueType): bool
	{
		return in_array($valueType, self::HIDDEN_VALUE_TYPES[$typeId] ?? [], true);
	}

	public static function filterValueTypes(string $typeId, array $valueTypes): array
	{
		return array_filter(
			$valueTypes,
			static fn($valueType): bool => !self::isHidden($typeId, (string)$valueType),
			ARRAY_FILTER_USE_KEY
		);
	}

	public static function removeHiddenValues(array &$entityData): void
	{
		foreach (array_keys(self::HIDDEN_VALUE_TYPES) as $typeId)
		{
			if (!isset($entityData[$typeId]) || !is_array($entityData[$typeId]))
			{
				continue;
			}

			$entityData[$typeId] = array_values(array_filter(
				$entityData[$typeId],
				static fn($row): bool => !self::isHidden($typeId, (string)($row['VALUE_TYPE'] ?? '')),
			));
		}
	}

	/**
	 * @param To[] $toList
	 * @return To[]
	 */
	public static function removeHiddenReceivers(array $toList): array
	{
		return array_values(array_filter(
			$toList,
			static fn(To $to): bool => !self::isHidden(
				(string)$to->getAddress()->getTypeId(),
				(string)$to->getAddress()->getValueType(),
			),
		));
	}
}
