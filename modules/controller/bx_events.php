<?php

/**
 * Класс-контейнер событий модуля <b>controller</b>.
 */
/** @link https://dev.1c-bitrix.ru/api_help/controller/events.php */
// OnBeforeSendCheckAuth описано в справочнике. Отправка в локальной версии 26.1100.0 не найдена.
class _CEventsController
{
    /**
     * после отключения управляемого сайта.
     *
     * <i>Вызывается в методе:</i><br>
     * CAllControllerMember::CloseMember
     * Источник: classes/general/controllermember.php.
     */
    public static function OnAfterCloseMember(&$arFields) {}

    /**
     * перед обновлением счётчиков сайта. Позволяет модифицировать код обновляющего счётчика.
     *
     * <i>Вызывается в методе:</i><br>
     * CAllControllerMember::UpdateCounters
     * Источник: classes/general/controllermember.php.
     */
    public static function OnBeforeUpdateCounters($arMember, $ar_group, &$strCommand) {}

    /**
     * перед добавлением клиента.
     *
     * <i>Вызывается в методе:</i><br>
     * CControllerMember::CheckFields
     * $ID равен false. Возврат false прерывает добавление.
     * Источник: classes/general/controllermember.php.
     */
    public static function OnBeforeControllerMemberAdd($ID, &$arFields) {}

    /**
     * перед обновлением клиента.
     *
     * <i>Вызывается в методе:</i><br>
     * CControllerMember::CheckFields
     * Возврат false прерывает изменение.
     * Источник: classes/general/controllermember.php.
     */
    public static function OnBeforeControllerMemberUpdate($ID, &$arFields) {}

    /**
     * Источник: classes/general/controllermember.php.
     */
    public static function OnAfterRegisterMemberByTicket(&$arFields) {}

    /**
     * Источник: classes/general/controller.php. Параметры: [$this].
     */
    public static function OnBeforeControllerServerRequestSend(\Bitrix\Main\Event $event) {}

    /**
     * Источник: classes/general/controllermember.php.
     */
    public static function OnBeforeSetGroupSettings($arMember, $ar_group, &$strCommand) {}

    /**
     * Источник: classes/general/controllertask.php.
     */
    public static function OnBeforeTaskAdd($arFields) {}

    /**
     * Источник: lib/authgrant.php. Параметры: [&$result, $controllerMemberId, $granteeUserId, $granteeGroups].
     */
    public static function OnControllerMemberScopes(\Bitrix\Main\Event $event) {}

    /**
     * Источник: classes/general/controllergroup.php.
     */
    public static function OnGetGroupSettings() {}
}
