<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Field;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

/**
 * A required system field hidden from the user stays required of them. When such a field is empty, the action
 * of the user is refused with one error that names no field: the user cannot fill the field in, and the name
 * of a field hidden from them must not reach them through the text of a refusal either.
 *
 * This is the one place every check of the required fields asks - the operation of the factory and the
 * legacy `CheckFields` of the entities alike - so the refusal reads the same on every surface.
 *
 * The code of the refusal differs from {@see Field::ERROR_CODE_REQUIRED_FIELD_ATTRIBUTE} on purpose. The
 * clients open the window of the fields to fill in by that code and by the field it carries; a hidden field
 * has nothing to show in that window, so the refusal must reach the user as a plain message.
 *
 * A call without a user - an agent, a robot, an import run from the console - has nobody the field is hidden
 * from: nothing is hidden and the empty fields are reported one by one, as before the setting existed.
 *
 * @internal
 */
final class HiddenRequiredFieldGuard
{
	public const ERROR_CODE = 'CRM_FIELD_ERROR_REQUIRED_HIDDEN';

	private readonly SurfaceAvailability $availability;

	public function __construct(?SurfaceAvailability $availability = null)
	{
		$this->availability = $availability ?? ServiceLocator::getInstance()->get(SurfaceAvailability::class);
	}

	/**
	 * The names among the given ones that are hidden from the reader. The settings are read only when there
	 * is something to ask about: a caller passes the empty required fields, and with none of them the
	 * storage is not touched.
	 *
	 * @param string[] $fieldNames names in the dictionary of the caller
	 * @param int[]|null $categoryIds null - the pipeline is not known, the union over every pipeline
	 * @return list<string>
	 */
	public function hiddenAmong(
		array $fieldNames,
		int $entityTypeId,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		if ($fieldNames === [] || $readerId <= 0 || !EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$hiddenNames = $this->availability->unavailableNames(
			EntityType::fromId($entityTypeId),
			$categoryIds,
			$readerId,
			$dictionary,
		);
		if ($hiddenNames === [])
		{
			return [];
		}

		return array_values(array_intersect($fieldNames, $hiddenNames));
	}

	/**
	 * The errors of a check of the required fields of the factory with the errors of the empty hidden fields
	 * replaced by the one refusal. The errors of the fields the reader sees stay as they are, so the window
	 * of the fields to fill in still opens for them.
	 *
	 * @param Error[] $errors
	 * @param int[]|null $categoryIds
	 * @return Error[]
	 */
	public function concealRequiredErrors(
		array $errors,
		int $entityTypeId,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		$emptyFieldNames = [];
		foreach ($errors as $error)
		{
			$fieldName = self::requiredFieldNameOf($error);
			if ($fieldName !== null)
			{
				$emptyFieldNames[] = $fieldName;
			}
		}

		$hiddenNames = $this->hiddenAmong($emptyFieldNames, $entityTypeId, $categoryIds, $readerId, $dictionary);
		if ($hiddenNames === [])
		{
			return $errors;
		}

		$result = [];
		$hasRefusal = false;
		foreach ($errors as $error)
		{
			if (!in_array(self::requiredFieldNameOf($error), $hiddenNames, true))
			{
				$result[] = $error;
				$hasRefusal = $hasRefusal || $error->getCode() === self::ERROR_CODE;
			}
		}
		// A merged result may already carry the refusal: the errors are concealed again after the child adapters.
		if (!$hasRefusal)
		{
			$result[] = self::createError();
		}

		return $result;
	}

	public static function createError(): Error
	{
		return new Error(self::getMessage(), self::ERROR_CODE);
	}

	public static function getMessage(): string
	{
		Loc::loadMessages(__FILE__);

		return (string)Loc::getMessage('CRM_V2_SYSTEM_FIELD_REQUIRED_HIDDEN_FROM_USER');
	}

	/**
	 * Whether the text of the errors of a legacy entity carries the refusal. The legacy entities report their
	 * errors as one string without codes, and a surface still has to tell the refusal from the rest.
	 */
	public static function isRefusalIn(string $errorText): bool
	{
		$message = self::getMessage();

		return $message !== '' && str_contains($errorText, $message);
	}

	private static function requiredFieldNameOf(Error $error): ?string
	{
		if ($error->getCode() !== Field::ERROR_CODE_REQUIRED_FIELD_ATTRIBUTE)
		{
			return null;
		}

		$fieldName = $error->getCustomData()['fieldName'] ?? null;

		return is_string($fieldName) && $fieldName !== '' ? $fieldName : null;
	}
}
