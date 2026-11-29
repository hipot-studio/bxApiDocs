<?php

/**
 * Подсказки IDE по событиям модуля advertising.
 *
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/advertising/advertising_old.php
 */
class _CEventsAdvertising
{
	/**
	 * Перед созданием баннера. Возврат false отменяет запись.
	 * Источник: ../classes/general/advertising.php.
	 */
	public static function OnBeforeBannerAdd(&$arFields)
	{
	}

	/**
	 * Перед обновлением баннера. Возврат false отменяет запись.
	 * Источник: ../classes/general/advertising.php.
	 */
	public static function OnBeforeBannerUpdate(&$arFields)
	{
	}

	/**
	 * При регистрации клика по баннеру.
	 * Источник: ../classes/mysql/advertising.php.
	 */
	public static function onBannerClick($BANNER_ID, $arFields)
	{
	}
}
