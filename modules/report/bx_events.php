<?php

/**
 *
 * Класс-контейнер событий модуля <b>report</b>
 *
 * Перед действиями совместимого контроллера отправляется D7-событие onBeforeAction с дописанным именем действия. Параметры action и controller. Результат, отличный от SUCCESS, блокирует выполнение. Источник: lib/internals/controller.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/report/events/index.php
 */
class _CEventsReport
{
	/**
	 * перед добавлением отчета.
	 * <i>Вызывается в методе:</i><br>
	 * CReport::Add<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/report/events/index.php
	 * @author Bitrix
	 */
	public static function OnBeforeReportAdd(&$fields)
	{
	}

	/**
	 * перед удалением отчета.
	 * <i>Вызывается в методе:</i><br>
	 * CReport::Delete<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/report/events/index.php
	 * @author Bitrix
	 */
	public static function OnBeforeReportDelete($ID)
	{
	}

	/**
	 * перед обновлением отчета.
	 * <i>Вызывается в методе:</i><br>
	 * CReport::Update<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/report/events/index.php
	 * @author Bitrix
	 */
	public static function OnBeforeReportUpdate($ID, &$fields)
	{
	}

	/**
	 * после добавления отчета.
	 * <i>Вызывается в методе:</i><br>
	 * CReport::Add<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/report/events/index.php
	 * @author Bitrix
	 */
	public static function OnReportAdd($ID, &$fields)
	{
	}

	/**
	 * после удаления отчета.
	 * <i>Вызывается в методе:</i><br>
	 * CReport::Delete<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/report/events/index.php
	 * @author Bitrix
	 */
	public static function OnReportDelete($ID)
	{
	}

	/**
	 * после обновления отчета.
	 * <i>Вызывается в методе:</i><br>
	 * CReport::Update<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/report/events/index.php
	 * @author Bitrix
	 */
	public static function OnReportUpdate($ID, &$fields)
	{
	}
}
