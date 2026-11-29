<?php

/**
 *
 * Класс-контейнер событий модуля <b>push_pull</b>
 *
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/pull/push_pull_old.php
 * onPullOnlineEvent — событие JavaScript из справочника. Точка его отправки в локальных файлах не найдена.
 * D7-обработчики при обычной регистрации получают объект Bitrix\Main\Event.
 */
class _CEventsPush_pull
{
	/**
	 *
	 * <h4>Example</h4>
	 * <pre bgcolor="#323232" style="padding:5px;">
	 * BX.addCustomEvent("onPullOnlineEvent", function(command,params) {
	 *    if (command == 'user_authorize')
	 *    {
	 *    }
	 *    else if (command == 'user_logout')
	 *      {
	 *    }
	 *      else if (command == 'online_list')
	 *      {
	 *      }
	 *  });
	 * </pre>	 *
	 * @static
	 * @author Bitrix
	 */
	public static function onPullOnlineEvent($command, $params)
	{
	}

	/**
	 * При сборе зависимых модулей. Обработчик возвращает MODULE_ID и массив USE.
	 *
	 * Источник: classes/general/pull_options.php.
	 */
	public static function OnGetDependentModule()
	{
	}

	/**
	 * Перед отправкой push. Поддерживаемое значение результата заменяет режим отправки.
	 *
	 * Источник: classes/general/pull_push.php.
	 */
	public static function OnBeforeSendPush($userId, $mode, $arFields)
	{
	}

	/**
	 * При получении уникального хеша push-токена. Ядро берёт первый непустой результат.
	 *
	 * Источник: classes/general/pull_push.php.
	 */
	public static function onPushTokenUniqueHashGet($userId, $appId)
	{
	}

	/**
	 * При проверке отправки push. Ложное значение прекращает проверку и запрещает отправку.
	 *
	 * Источник: classes/general/pull_push.php.
	 */
	public static function ShouldMessageBeSent($message)
	{
	}

	/**
	 * При сборе дополнительных сервисов push. Обработчик возвращает описание сервиса или список описаний.
	 *
	 * Источник: lib/push/servicelist.php.
	 */
	public static function OnPushServicesBuildList()
	{
	}

	/**
	 * При сборе типов мобильных счётчиков. Параметров нет.
	 *
	 * Источник: lib/mobilecounter.php.
	 */
	public static function onGetMobileCounterTypes(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении значений мобильных счётчиков. Параметры USER_ID и SITE_ID.
	 *
	 * Источник: lib/mobilecounter.php.
	 */
	public static function onGetMobileCounter(\Bitrix\Main\Event $event)
	{
	}
}
