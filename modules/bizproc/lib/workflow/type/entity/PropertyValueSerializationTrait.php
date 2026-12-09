<?php

namespace Bitrix\Bizproc\Workflow\Type\Entity;

use Bitrix\Bizproc\BaseType\Value\UnserializeAllowedClasses;

trait PropertyValueSerializationTrait
{
	public static function getPropertyValueSaveModifiers(): array
	{
		return [
			static fn($value) => serialize($value),
		];
	}

	public static function getPropertyValueFetchModifiers(): array
	{
		return [
			static fn($value) => $value === null ? null : self::unserializePropertyValue((string)$value),
		];
	}

	private static function unserializePropertyValue(string $value): mixed
	{
		try
		{
			$result = unserialize($value, ['allowed_classes' => UnserializeAllowedClasses::DATE_VALUES]);
		}
		catch (\Throwable)
		{
			return null;
		}

		if ($result === false && $value !== serialize(false))
		{
			return null;
		}

		return $result;
	}
}
