<?php

namespace Bitrix\UI\UserField\Types;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\Result;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\UserField\Internal\PostSaveCallback;
use Bitrix\Main\UserField\Types\FileType;
use Bitrix\Main\UserField\Types\StringType;
use Bitrix\UI\Format\BBCode\Converter;
use Bitrix\UI\Format\BBCode\Whitelist;
use CUserTypeManager;

Loc::loadMessages(__FILE__);

class RichTextType extends StringType
{
	private static array $diskSaveContexts = [];

	public const
		USER_TYPE_ID = 'rich_text',
		RENDER_COMPONENT = 'bitrix:ui.field.richtext';

	public static function getDescription(): array
	{
		return [
			'DESCRIPTION' => Loc::getMessage('USER_TYPE_UI_RICH_TEXT_DESCRIPTION'),
			'BASE_TYPE' => CUserTypeManager::BASE_TYPE_STRING,
		];
	}

	public static function prepareSettings(array $userField): array
	{
		$size = (int)($userField['SETTINGS']['SIZE'] ?? 0);
		$rows = (int)($userField['SETTINGS']['ROWS'] ?? 0);
		$min = (int)($userField['SETTINGS']['MIN_LENGTH'] ?? 0);
		$max = (int)($userField['SETTINGS']['MAX_LENGTH'] ?? 0);
		$fileSettings = FileType::prepareSettings($userField);

		return [
			'SIZE' => ($size <= 1 ? 20 : ($size > 255 ? 255 : $size)),
			'ROWS' => ($rows <= 1 ? 1 : ($rows > 50 ? 50 : $rows)),
			'MIN_LENGTH' => $min,
			'MAX_LENGTH' => $max,
			'DEFAULT_VALUE' => (string)($userField['SETTINGS']['DEFAULT_VALUE'] ?? ''),
			'MAX_ALLOWED_SIZE' => $fileSettings['MAX_ALLOWED_SIZE'],
			'EXTENSIONS' => $fileSettings['EXTENSIONS'],
		];
	}

	public static function onBeforeSave(array $userField, $value, $userId = null): string
	{
		$cleanerClass = \Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskAttachmentCleaner::class;
		if (
			is_string($userField['ENTITY_ID'] ?? null)
			&& str_starts_with($userField['ENTITY_ID'], 'CRM_')
			&& Loader::includeModule('crm')
			&& class_exists($cleanerClass)
		)
		{
			$cleaned = $cleanerClass::normalizeDuringCleanup(
				$userField, $value,
			);
			if ($cleaned !== null)
			{
				return $cleaned;
			}
		}

		$context = self::getActiveDiskSaveContext($userField);
		if ($context !== null)
		{
			[$session, $object] = $context;
			$final = self::commitDiskValue($session, $userField);
			if ($object->entity->getUfId() !== null)
			{
				PostSaveCallback::stagePersistedValue($object, $userField['FIELD_NAME'], $final);
			}

			return (string)$final;
		}

		if (is_string($value) && stripos($value, '[disk') !== false)
		{
			$sessionClass = \Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSaveSession::class;
			if (Loader::includeModule('crm') && class_exists($sessionClass))
			{
				$saved = $sessionClass::normalizeSavedFieldValue($userField, $value);
				if ($saved !== null)
				{
					return $saved;
				}
			}
		}

		return Emoji::encode(Whitelist::normalize((string)$value));
	}

	public static function onBeforeSaveAll(array $userField, array $values, $userId = null): array
	{
		$context = self::getActiveDiskSaveContext($userField);
		if ($context !== null)
		{
			[$session, $object] = $context;
			$final = self::commitDiskValue($session, $userField);
			if ($object->entity->getUfId() !== null)
			{
				PostSaveCallback::stagePersistedValue($object, $userField['FIELD_NAME'], $final);
			}

			return $final;
		}

		$result = [];
		foreach ($values as $value)
		{
			$normalized = self::onBeforeSave($userField, $value, $userId);
			if ($normalized !== '')
			{
				$result[] = $normalized;
			}
		}

		return $result;
	}

	public static function runWithDiskSaveContext(object $session, EntityObject $object, callable $save): Result
	{
		self::$diskSaveContexts[] = [$session, $object];
		try
		{
			return $save();
		}
		finally
		{
			array_pop(self::$diskSaveContexts);
			PostSaveCallback::clearPersistedValues($object);
		}
	}

	private static function getActiveDiskSaveContext(array $userField): ?array
	{
		$context = end(self::$diskSaveContexts);
		if (
			!is_array($context)
			|| !is_string($userField['ENTITY_ID'] ?? null)
			|| !str_starts_with($userField['ENTITY_ID'], 'CRM_')
			|| !Loader::includeModule('crm')
		)
		{
			return null;
		}

		$sessionClass = \Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSaveSession::class;
		if (!class_exists($sessionClass))
		{
			return null;
		}

		[$session, $object] = $context;
		if (
			!$session instanceof $sessionClass
			|| !$session->matchesField($userField, (int)$object->getId())
		)
		{
			return null;
		}

		return $context;
	}

	public static function onAfterAdd(
		array $userField,
		mixed $value,
		$userId = null,
		?EntityObject $object = null,
	): mixed
	{
		$session = self::getDiskSaveSession($userField, $object);
		if ($session === null)
		{
			return $value;
		}

		return self::commitDiskValue($session, $userField);
	}

	private static function commitDiskValue(object $session, array $userField): mixed
	{
		$fieldName = (string)$userField['FIELD_NAME'];
		$valueId = (int)($userField['VALUE_ID'] ?? $userField['ENTITY_VALUE_ID'] ?? 0);
		$finalValue = $session->finalizeField($fieldName, $valueId);
		$session->afterFieldPersisted($fieldName, $valueId);

		return $finalValue;
	}

	private static function getDiskSaveSession(array $userField, ?EntityObject $object): ?object
	{
		if (
			$object === null
			|| !is_string($userField['ENTITY_ID'] ?? null)
			|| !str_starts_with($userField['ENTITY_ID'], 'CRM_')
			|| !Loader::includeModule('crm')
		)
		{
			return null;
		}

		$sessionClass = \Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSaveSession::class;
		if (!class_exists($sessionClass))
		{
			return null;
		}
		$session = $object->customData->get($sessionClass::ITEM_CONTEXT_KEY);

		return $session instanceof $sessionClass
			&& $session->matchesField($userField, (int)$object->getId())
				? $session
				: null;
	}

	public static function onBeforeDeleteValues(array $userField, iterable $savedValuesFromServer): Result
	{
		$cleanerClass = \Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskAttachmentCleaner::class;
		if (
			!is_string($userField['ENTITY_ID'] ?? null)
			|| !str_starts_with($userField['ENTITY_ID'], 'CRM_')
			|| !Loader::includeModule('crm')
			|| !class_exists($cleanerClass)
		)
		{
			return new Result();
		}

		return (new $cleanerClass())
			->deleteFieldValues($userField, $savedValuesFromServer)
		;
	}

	public static function onAfterFetch(array $userField, array $fetched): string
	{
		return Emoji::decode((string)($fetched['VALUE'] ?? ''));
	}

	public static function onSearchIndex(array $userField): ?string
	{
		$value = parent::onSearchIndex($userField);
		if (!is_string($value) || $value === '')
		{
			return $value;
		}

		return Converter::toPlainText($value);
	}
}
