<?php

/**
 *
 * Класс-контейнер событий модуля <b>seo</b>
 *
 */
class _CEventsSeo
{
	/**
	 * <p>Событие предназначено для назначения собственных проверок и вывода собственных рекомендаций в инструменте <b>Страница</b> модуля <b>Поисковая
	 * оптимизация</b>.</p> <br><br>
	 *
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/seo/events/onpagecheck.php
	 * @author Bitrix
	 * При ложном результате ошибка из APPLICATION добавляется к рекомендациям страницы.
	 * Источник: classes/general/seo_page_checker.php.
	 */
	public static function onPageCheck($request, $response, $metadata, $index)
	{
	}

	/**
	 * <p>Событие <b>OnSeoCountersGetList</b> предназначено для подключения собственного программного счетчика.</p> <a name="examples"></a>
	 *
	 *
	 * @return mixed
	 *
	 * <h4>Example</h4>
	 * <pre bgcolor="#323232" style="padding:5px;">
	 * function MyOnSeoCountersGetList()
	 * {
	 *   $value = rand(100, 500);
	 *   return
	 *       '&lt;div style="width: 150px; text-align: center; border: solid 1px red; margin: 1px; padding: 5px;"&gt;Тестовый счетчик:
	 *     &lt;b&gt;'.$value.'&lt;/b&gt;&lt;/div&gt;'
	 *       .'&lt;!--/Start webdew.ro/--&gt;&lt;a href="http://www.webdew.ro/utils.php"&gt;&lt;img
	 *     src="http://www.webdew.ro/pagerank/free-pagerank-display.php?a=getCode&amp;s=goo" title="Free PageRank Display Code" border="0px" alt="PageRank"
	 *     /&gt;&lt;/a&gt;&lt;!--/End webdew.ro/--&gt;';
	 * }
	 *
	 * addEventHandler('seo', 'OnSeoCountersGetList', 'MyOnSeoCountersGetList');
	 * </pre>
	 *
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/seo/events/onseocountersgetlist.php
	 * @author Bitrix
	 * Описано в справочнике. Отправка в локальной версии 26.1100.0 не найдена.
	 */
	public static function OnSeoCountersGetList()
	{
	}

	/**
	 * Источник: lib/catalog/catalogwebhookhandler.php. Ключи параметров: payload.
	 */
	public static function OnCatalogWebhook(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: lib/webhook/service.php. Ключи параметров: PAYLOAD.
	 */
	public static function OnWebHook(\Bitrix\Main\Event $event) {}
}
?>