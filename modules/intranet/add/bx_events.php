<?php

/**
 * Подсказки IDE по событиям модуля intranet.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsIntranet
{

	/**
	 * Источник: ../lib/absence/event.php. Ключи параметров: userId, absenceType, activeFrom, activeTo, initiatorUserId.
	 */
	public static function onAddAbsence(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Public/Command/MainTool/ApplySelectionHandler.php. Ключи параметров: SITE_ID, VALUE.
	 * Источник: ../lib/controller/leftmenu.php. Ключи параметров: SITE_ID, VALUE.
	 * Источник: ../lib/controller/maintool.php. Ключи параметров: SITE_ID, VALUE.
	 */
	public static function onAfterChangeLeftMenuPreset(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/invite_dialog.php.
	 * Источник: ../lib/Internal/Util/TransferUser.php.
	 */
	public static function OnAfterTransferEMailUser($arUser) {}

	/**
	 * Источник: ../classes/general/invite_dialog.php.
	 */
	public static function OnAfterTransferExtranetUser($arUser) {}

	/**
	 * Источник: ../lib/User/Command/DeleteOrFireUserCommand.php. Ключи параметров: event, user.
	 * Источник: ../lib/User/Command/FireUserCommand.php. Ключи параметров: event, user.
	 */
	public static function onAfterUserFire(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Internal/Util/TransferUser.php. Ключи параметров: user.
	 * Источник: ../lib/Public/Service/RegistrationService.php. Ключи параметров: user.
	 * Источник: ../lib/Service/RegistrationService.php. Ключи параметров: user, invitation.
	 */
	public static function onAfterUserRegistration(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Public/Service/InvitationService.php. Ключи параметров: invitation.
	 */
	public static function onBeforeInviteUser(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/binding/menu.php. Параметры отсутствуют.
	 */
	public static function onBuildBindingMap(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/binding/menu.php. Параметры отсутствуют.
	 */
	public static function onBuildBindingMenu(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/controller/invite.php. Ключи параметров: collabId, userId.
	 */
	public static function onCopyCollabInviteLink(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/controller/invite.php. Ключи параметров: userId.
	 */
	public static function OnCopyRegisterUrl(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/handlers.php. Ключи параметров: userId, oldDepartmentList, newDepartmentList.
	 */
	public static function onEmployeeDepartmentsChanged(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/User/Command/DeleteOrFireUserCommand.php. Ключи параметров: user.
	 * Источник: ../lib/User/Command/FireUserCommand.php. Ключи параметров: user.
	 */
	public static function onIntegratorUserFired(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/intranet.otp.info/class.php.
	 */
	public static function OnIntranetPopupShow() {}

	/**
	 * Источник: ../lib/component/userprofile.php. Ключи параметров: profileId.
	 */
	public static function onProfileConfigAdditionalBlocks(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Internal/Integration/AiAssistant/Tools/Collab/InvitationLink/RegenerateInvitationLinkTool.php. Ключи параметров: collabId, userId.
	 * Источник: ../lib/controller/invite.php. Ключи параметров: collabId, userId.
	 */
	public static function onRegenerateCollabInviteLink(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/invite_dialog.php.
	 * Источник: ../lib/Internal/Util/TransferUser.php.
	 * Источник: ../lib/Public/Service/RegistrationService.php.
	 * Источник: ../lib/Service/RegistrationService.php.
	 */
	public static function OnRegisterUser($arFields) {}

	/**
	 * Источник: ../lib/Public/Service/InvitationService.php. Ключи параметров: invitedUser, invitation, isFirstInvitation.
	 */
	public static function onSendInviteUser(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/intranet.settings/class.php. Ключи параметров: providers.
	 */
	public static function onSettingsProvidersCollect(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/intranet.settings/class.php. Ключи параметров: query.
	 */
	public static function onSettingsSearchOutLinks(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/invite_dialog.php.
	 * Источник: ../lib/Internal/Util/TransferUser.php.
	 */
	public static function OnTransferEMailUser(&$arFields) {}

	/**
	 * Источник: ../classes/general/invite_dialog.php.
	 */
	public static function OnTransferExtranetUser(&$arFields) {}

	/**
	 * Источник: ../classes/general/invite_dialog.php. Ключи параметров: originatorId, userId, type.
	 */
	public static function onUserAdded(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/util.php. Ключи параметров: originatorId, userId, type.
	 */
	public static function onUserAdminRigths(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Internal/Service/User/InitializeUserCommandEffectService.php. Ключи параметров: invitationFields, userId.
	 */
	public static function onUserFirstInitialization(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Public/Service/InvitationService.php. Ключи параметров: originatorId, userId, invitedUsers.
	 * Источник: ../lib/Service/RegistrationService.php. Ключи параметров: originatorId, userId, type.
	 * Источник: ../lib/invitation.php. Ключи параметров: originatorId, userId, type.
	 */
	public static function onUserInvited(\Bitrix\Main\Event $event) {}
}
