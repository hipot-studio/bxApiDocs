<?php

/**
 *
 * Класс-контейнер событий модуля <b>support</b>.
 * CTicket::ExecuteEvents передаёт возвращённое значение следующему обработчику.
 * Обработчики, меняющие поля обращения или письма, должны вернуть их массив.
 * OnBeforeUseCoupon и OnAfterSendCouponEMail указаны в справочнике для старых версий.
 * В локальном CSupportSuperCoupon::UseCoupon точки их отправки отсутствуют.
 *
 * @link https://dev.1c-bitrix.ru/api_help/support/support_events/events.php
 *
 */
class _CEventsSupport
{
	/**
	 * после использования купона.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * CSupportSuperCoupon::UseCoupon
	 */
	public static function OnAfterUseCoupon($coupon, $arCoupon, $arFields, $arLogFields)
	{
	}

	/**
	 * перед пересылкой купона по e-mail.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * CSupportSuperCoupon::UseCoupon
	 */
	public static function OnBeforeSendCouponEMail($arMail)
	{
	}

	/**
	 * перед добавлением тикета.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * <a href="http://dev.1c-bitrix.ru/api_help/support/classes/cticket/set.php">CTicket::Set</a>
	 */
	public static function OnBeforeTicketAdd($arFields, $isNew, &$eventType)
	{
	}

	/**
	 * перед удалением тикета.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * <a href="http://dev.1c-bitrix.ru/api_help/support/classes/cticket/delete.php">CTicket::Delete</a>
	 */
	public static function OnBeforeTicketDelete($ticketID, $isNew, &$eventType)
	{
	}

	/**
	 * перед изменением тикета.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * <a href="http://dev.1c-bitrix.ru/api_help/support/classes/cticket/set.php">CTicket::Set</a>
	 */
	public static function OnBeforeTicketUpdate($arFields, $isNew, &$eventType)
	{
	}

	/**
	 * при удалении тикета.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * <a href="http://dev.1c-bitrix.ru/api_help/support/classes/cticket/delete.php">CTicket::Delete</a>
	 */
	public static function OnTicketDelete($ticketID, $isNew, &$eventType)
	{
	}

	/**
	 * после добавления тикета.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * <a href="http://dev.1c-bitrix.ru/api_help/support/classes/cticket/set.php">CTicket::Set</a>
	 */
	public static function OnAfterTicketAdd($arFields, $isNew, &$eventType)
	{
	}

	/**
	 * после изменения тикета.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * <a href="http://dev.1c-bitrix.ru/api_help/support/classes/cticket/set.php">CTicket::Set</a>
	 */
	public static function OnAfterTicketUpdate($arFields, $isNew, &$eventType)
	{
	}

	/**
	 * перед отправкой письма клиенту модуля <b>Тех. поддержка</b>.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * CTicket::Set_sendMails
	 */
	public static function OnBeforeSendMailToAuthor($arFields, $isNew, &$eventType)
	{
	}

	/**
	 * перед отправкой письма сотруднику модуля <b>Тех. поддержка</b>.
	 *
	 * <i>Вызывается в методе:</i><br>
	 * CTicket::Set_sendMails
	 */
	public static function OnBeforeSendMailToSupport($arFields, $isNew, &$eventType)
	{
	}

	/**
	 * Перед отметкой о просрочке. Возвращённый массив становится полями обращения для дальнейшей обработки.
	 *
	 * Источник: classes/general/reminder.php.
	 */
	public static function OnBeforeTicketExpire($ticketID, $arFields)
	{
	}

	/**
	 * Перед уведомлением о сроке ответа. Возвращённый массив становится полями для дальнейшей обработки.
	 *
	 * Источник: classes/general/reminder.php.
	 */
	public static function OnBeforeTicketNotify($ticketID, $arFields)
	{
	}
}
