<?php

namespace Bitrix\Recyclebin\Internals\UserFieldManager;

use Bitrix\Main\Loader;
use Bitrix\UI\UserField\RichText\File\Lifecycle;
use Throwable;

class Factory
{
	public static function getManager(array $userField): BaseField
	{
		return match ($userField['USER_TYPE_ID'])
		{
			'rich_text' => self::isDiskRichTextField($userField)
				? new DiskRichTextField($userField)
				: ((self::isTrustedRichTextField($userField)
					|| (array_key_exists(RichTextField::SNAPSHOT_KEY, $userField)
						&& (!self::isRichTextLifecycleAvailable()
							|| ($userField[RichTextField::SNAPSHOT_KEY]['version'] ?? null) === 2)))
					? new RichTextField($userField)
					: new BaseField($userField)),
			\Bitrix\Main\UserField\Types\FileType::USER_TYPE_ID => new FileField($userField),
			\Bitrix\Main\UserField\Types\DateType::USER_TYPE_ID,
			\Bitrix\Main\UserField\Types\DateTimeType::USER_TYPE_ID => new DateField($userField),
			default => new BaseField($userField),
		};
	}

	private static function isDiskRichTextField(array $field): bool
	{
		if (
			!Loader::includeModule('crm')
			|| !Loader::includeModule('disk')
			|| !class_exists(\Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSnapshotService::class)
			|| !class_exists(\Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSnapshotCleanupAgent::class)
			|| !class_exists(\Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyPlan::class)
			|| !class_exists(\Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyIntent::class)
			|| !class_exists(\Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParser::class)
		)
		{
			return false;
		}

		if (($field[RichTextField::SNAPSHOT_KEY]['version'] ?? null) === 2)
		{
			return true;
		}
		$ufEntityId = $field['ENTITY_ID'] ?? null;
		if (!is_string($ufEntityId) || !str_starts_with($ufEntityId, 'CRM_'))
		{
			return false;
		}
		$typeId = (int)\CCrmOwnerType::ResolveIDByUFEntityID($ufEntityId);
		if (!in_array($typeId, [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
		], true) && !\CCrmOwnerType::isPossibleDynamicTypeId($typeId))
		{
			return false;
		}

		return \Bitrix\Crm\Service\Container::getInstance()->getFactory($typeId)?->getUserFieldEntityId() === $ufEntityId;
	}

	private static function isTrustedRichTextField(array $userField): bool
	{
		try
		{
			$identity = self::getRichTextFieldIdentity($userField);

			return self::isRichTextLifecycleAvailable()
				&& $identity !== null
				&& (new Lifecycle())->isFieldTrusted($identity);
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private static function isRichTextLifecycleAvailable(): bool
	{
		try
		{
			if (!Loader::includeModule('ui') || !class_exists(Lifecycle::class))
			{
				return false;
			}

			$lifecycle = new Lifecycle();
			foreach (['cloneValues', 'isFieldTrusted', 'createAuthorizedSavedValue', 'prepareRestoredValues', 'deleteValuesFiles'] as $method)
			{
				if (!is_callable([$lifecycle, $method]))
				{
					return false;
				}
			}

			return true;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private static function getRichTextFieldIdentity(array $userField): ?array
	{
		if (
			(int)($userField['ID'] ?? 0) > 0
			&& (string)($userField['ENTITY_ID'] ?? '') !== ''
			&& (string)($userField['FIELD_NAME'] ?? '') !== ''
		)
		{
			return $userField;
		}

		$snapshotField = $userField[RichTextField::SNAPSHOT_KEY]['field'] ?? null;
		if (!is_array($snapshotField))
		{
			return null;
		}

		return [
			'ID' => $snapshotField['id'] ?? null,
			'ENTITY_ID' => $snapshotField['entityId'] ?? null,
			'FIELD_NAME' => $snapshotField['fieldName'] ?? null,
		];
	}
}
