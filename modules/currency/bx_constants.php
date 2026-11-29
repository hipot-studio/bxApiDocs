<?php

/**
 * Подсказки IDE по глобальным константам модуля currency.
 */


/** Резервный TTL кеша валют при отсутствии CURRENCY_CACHE_TIME. Значение 10800 приведено в закомментированном объявлении include.php. */
define('CURRENCY_CACHE_DEFAULT_TIME', 10_800);

/** Исторический адрес справочника ISO по валютам. Объявление в локальном include.php закомментировано. */
define('CURRENCY_ISO_STANDART_URL', 'http://www.iso.org/iso/home/standards/currency_codes.htm');

// ADMIN_MODULE_NAME
define('ADMIN_MODULE_NAME', 'currency');

// ADMIN_MODULE_ICON
define('ADMIN_MODULE_ICON', '<a href="/bitrix/admin/currencies_rates.php?lang='.LANGUAGE_ID.'"><img src="/bitrix/images/currency/currency.gif" width="48" height="48" border="0" alt="'.GetMessage('CURRENCY_ICON_TITLE').'" title="'.GetMessage('CURRENCY_ICON_TITLE').'"></a>');

/**
 * Время кеширования в секундах. Читается вместо резервного TTL, если константа определена.
 *
 * Источник: lib/currencymanager.php.
 */
define('CURRENCY_CACHE_TIME', 10_800);

/**
 * Истинное значение отключает кеш в методах получения списка валют и курсов, которые проверяют этот флаг.
 *
 * Источник: general/currency.php, general/currency_rate.php.
 */
define('CURRENCY_SKIP_CACHE', true);
