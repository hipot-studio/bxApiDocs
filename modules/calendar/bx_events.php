<?php

/**
 * Класс-контейнер событий модуля <b>calendar</b>.
 */
/** @link https://dev.1c-bitrix.ru/api_d7/bitrix/calendar/calendar_old.php */
class _CEventsCalendar
{
    /**
     * в момент вывода на страницу базовой верстки календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendarSceleton::Build
     * Отправка в локальной версии 26.1100.0 не найдена.
     */
    public static function OnAfterBuildSceleton() {}

    /**
     * после удаления события календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendarEvent::Delete
     * Источник: classes/general/calendar_event.php.
     */
    public static function OnAfterCalendarEventDelete($id, $entry, $userId) {}

    /**
     * после изменения события календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendarEvent::Edit
     * Обработчик вызывается после фиксации транзакции.
     * Источник: classes/general/calendar.php.
     */
    public static function OnAfterCalendarEventEdit($eventFields, $bNew, $userId) {}

    /**
     * после обновления пользовательских полей календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendarEvent::UpdateUserFields
     * Источник: classes/general/calendar_event.php.
     */
    public static function OnAfterCalendarEventUserFieldsUpdate($eventId, $arFields) {}

    /**
     * перед выводом на страницу базовой верстки календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendarSceleton::Build
     * Отправка в локальной версии 26.1100.0 не найдена.
     */
    public static function OnBeforeBuildSceleton() {}

    /**
     * перед удалением события календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendarEvent::Delete
     * Источник: classes/general/calendar_event.php.
     */
    public static function OnBeforeCalendarEventDelete($id, $entry) {}

    /**
     * в момент отсылки напоминания о событии календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendar::ReminderAgent
     * Источник: classes/general/calendar_reminder.php.
     */
    public static function OnRemindEvent($argument1) {}

    /**
     * при отсылке ряда уведомлений календаря.
     *
     * <i>Вызывается в методе:</i><br>
     * CCalendar::SendMessage
     * Источник: classes/general/calendar_notify.php.
     */
    public static function OnSendInvitationMessage($params) {}

    /**
     * Источник: classes/general/calendar_sect.php.
     */
    public static function OnAfterCalendarSectionAdd($id, $sectionFields) {}

    /**
     * Источник: classes/general/calendar_sect.php.
     */
    public static function OnAfterCalendarSectionDelete($id) {}

    /**
     * Источник: classes/general/calendar_sect.php.
     */
    public static function OnAfterCalendarSectionUpdate($id, $sectionFields) {}

    /**
     * Источник: lib/userfield/resourcebooking.php.
     */
    public static function onAfterResourceBookingAdd($argument1) {}

    /**
     * Источник: classes/general/calendar.php.
     */
    public static function OnGetMeetingSectionForUser($userId, &$result) {}

    /**
     * Источник: lib/core/queue/rule/rulemaster.php. Ключи параметров: queue.
     */
    public static function OnPushToTargetQueue(\Bitrix\Main\Event $event) {}

    /**
     * Источник: lib/sharing/crm/notifymanager.php. Параметры: $eventData.
     */
    public static function onSharedCrmActions(\Bitrix\Main\Event $event) {}
}
