<?php

/**
 * Подсказки IDE по событиям модуля sign.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsSign
{

	/**
	 * Источник: ../lib/Operation/ChangeDocumentStatus.php. Ключи параметров: documentUid, companyUid, statusCode, statusName.
	 */
	public static function SIGN_DOCUMENT_STATUS_CHANGED(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Service/Integration/HumanResources/HcmLinkSignedFileService.php. Ключи параметров: company, memberId.
	 */
	public static function SIGN_HCMLINK_DOCUMENT_SIGNED(\Bitrix\Main\Event $event) {}
}
