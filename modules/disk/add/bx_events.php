<?php

/**
 * Подсказки IDE по событиям модуля disk.
 * D7-обработчик при обычной регистрации получает объект события.
 * Через методы регистрации с суффиксом Compatible передаются значения его параметров.
 * Совместимый контроллер действий также формирует имена событий из onBeforeAction и имени действия.
 * Источник формирования: ../lib/internals/controller.php.
 *
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/disk/events/index.php
 */
class _CEventsDisk
{
	/**
	 * При предварительной загрузке прав пользователя. Параметры userId, rightsByObjectId.
	 * Источник: ../lib/rightsmanager.php.
	 */
	public static function OnPreloadUserRights(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении прав пользователя на объект. Параметры userId, objectId, rights.
	 * Источник: ../lib/rightsmanager.php.
	 */
	public static function OnRetrievingUserRights(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления файла. Параметр 0 содержит объект файла.
	 * Источник: ../lib/file.php.
	 */
	public static function onAfterAddFile(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления файла. Параметры 0–2 содержат ID файла, ID пользователя и массив со STORAGE_ID.
	 * Источник: ../lib/file.php, ../lib/filelink.php.
	 */
	public static function onAfterDeleteFile(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления версии файла. Параметр 0 содержит объект версии.
	 * Источник: ../lib/version.php.
	 */
	public static function onAfterAddVersion(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления прикреплённого объекта. Параметр attachedObject содержит его прежние поля.
	 * Источник: ../lib/attachedobject.php, ../lib/Public/Event/OnAfterDeleteAttachedObjectEvent.php.
	 */
	public static function onAfterDeleteAttachedObject(\Bitrix\Disk\Public\Event\OnAfterDeleteAttachedObjectEvent $event)
	{
	}

	/**
	 * После добавления внешней ссылки. Параметры 0 и 1 содержат объект Диска и данные ссылки.
	 * Источник: ../lib/baseobject.php.
	 */
	public static function onAfterAddExternalLinkToObject(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После переименования. Параметры 0–2 содержат объект, старое и новое имя.
	 * Источник: ../lib/baseobject.php.
	 */
	public static function onAfterRenameObject(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После перемещения. Параметр 0 содержит объект.
	 * Источник: ../lib/baseobject.php.
	 */
	public static function onAfterMoveObject(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После отметки объекта удалённым. Параметры 0–2 содержат объект, ID пользователя и тип удаления.
	 * Источник: ../lib/baseobject.php.
	 */
	public static function onAfterMarkDeletedObject(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После восстановления. Параметры 0 и 1 содержат объект и ID пользователя.
	 * Источник: ../lib/baseobject.php.
	 */
	public static function onAfterRestoreObject(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления ссылки на файл. Параметр 0 содержит модель ссылки.
	 * Источник: ../lib/filelink.php.
	 */
	public static function onAfterAddFileLink(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления папки. Параметры 0 и 1 содержат ID папки и ID пользователя.
	 * Источник: ../lib/folder.php.
	 */
	public static function onAfterDeleteFolder(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления хранилища. Параметр 0 содержит объект хранилища.
	 * Источник: ../lib/storage.php.
	 */
	public static function onAfterAddStorage(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления хранилища. Параметры 0 и 1 содержат ID хранилища и ID пользователя.
	 * Источник: ../lib/storage.php.
	 */
	public static function onAfterDeleteStorage(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При первом использовании синхронизации за день. Параметров нет.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFirstUsageByDay(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После создания файла через совместимый контроллер синхронизации.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFileAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После обновления файла через совместимый контроллер синхронизации.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFileUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления файла через совместимый контроллер синхронизации.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFileDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После создания папки через совместимый контроллер синхронизации.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFolderAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После обновления папки через совместимый контроллер синхронизации.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFolderUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления папки через совместимый контроллер синхронизации.
	 * Источник: ../lib/bitrix24disk/legacy/storagecontroller.php.
	 */
	public static function OnAfterDiskFolderDelete(\Bitrix\Main\Event $event)
	{
	}
}
