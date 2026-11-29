<?php

/**
 *
 * Класс-контейнер событий модуля <b>statistic</b>
 *
 * OnCityLookup вызывается без аргументов. Обработчик возвращает объект определителя города с методами GetDescription() и IsInstalled(). Источник: classes/general/city.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/statistic/events/index.php
 */
class _CEventsStatistic
{
	/**
	 * при поиске города. Позволяет использовать альтернативные механизмы определения города посетителя. В качестве примера можно посмотреть
	 * <code>/bitrix/modules/statistic/tools/geoip*.php</code>.
	 * <i>Вызывается в методе:</i><br>
	 * CCity::GetHandler<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/statistic/events/index.php
	 * @author Bitrix
	 */
	public static function OnCityLookup()
	{
	}
}
