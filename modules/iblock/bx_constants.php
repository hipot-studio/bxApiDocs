<?php

/**
 * Подсказки IDE по глобальным константам, которые определяет или читает iblock.
 */

/**
 * Совместимый символьный код типа свойства, связывающего предложение с товаром.
 *
 * Источник: classes/general/prop_element_sku.php.
 */
define('BT_UT_SKU_CODE', 'SKU');

/**
 * Признак AJAX-режима административной части. Устанавливается при обработке
 * запроса к списку торговых предложений.
 *
 * Источник: classes/general/subelement.php.
 */
define('ADMIN_AJAX_MODE', true);

/**
 * Время кеширования типов инфоблоков в секундах. false отключает этот кеш
 * в классических методах, которые проверяют значение константы.
 *
 * Источник: iblock.php, classes/general/iblocktype.php.
 */
define('CACHED_b_iblock_type', 36000);

/**
 * Время кеширования данных инфоблоков в секундах. false отключает кеш.
 *
 * Источник: iblock.php, classes/general/iblock.php.
 */
define('CACHED_b_iblock', 36000);

/**
 * Размер группы идентификаторов в кеше инфоблоков.
 *
 * Источник: iblock.php, classes/general/iblock.php.
 */
define('CACHED_b_iblock_bucket_size', 20);

/**
 * Время кеширования вариантов списочных свойств в секундах. false отключает кеш.
 *
 * Источник: iblock.php, classes/general/iblockpropertyenum.php.
 */
define('CACHED_b_iblock_property_enum', 36000);

/**
 * Размер группы идентификаторов свойств в кеше вариантов списков.
 *
 * Источник: iblock.php, classes/general/iblockpropertyenum.php.
 */
define('CACHED_b_iblock_property_enum_bucket_size', 100);

/**
 * Признак обработки страницы 404. Tools::process404() задаёт 'Y' при включённом
 * параметре $defineConstant. HTTP-статус управляется отдельно параметром $setStatus.
 *
 * Источник: lib/component/tools.php.
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/iblock/component/tools/process404.php
 */
define('ERROR_404', "Y");

/**
 * Исторический пример идентификатора модуля для административной части.
 * Строка определения в локальном prolog.php закомментирована.
 */
define('ADMIN_MODULE_NAME', "iblock");

/**
 * Исторический пример разметки значка модуля для административной части.
 * Строка определения в локальном prolog.php закомментирована.
 */
define('ADMIN_MODULE_ICON', "<img src=\"/bitrix/images/iblock/iblock.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("IBLOCK_ICON_HINT")."\" title=\"".GetMessage("IBLOCK_ICON_HINT")."\">");


/**
 * Tools::process404() устанавливает флаг, если выводит страницу ошибки и флаг ещё не определён.
 *
 * Источник: lib/component/tools.php.
 */
define('BX_URLREWRITE', true);

/**
 * MySQL-импорт CommerceML индексирует временные таблицы сразу после создания, если константа определена.
 *
 * Источник: classes/mysql/cml2.php.
 */
define('BX_XML_CREATE_INDEXES_IMMEDIATELY', true);

/**
 * Строковый идентификатор зарегистрированного построителя административных URL. Используется при автоматическом выборе. IBLOCK — идентификатор встроенного построителя.
 *
 * Источник: lib/url/adminpage/buildermanager.php.
 */
define('URL_BUILDER_TYPE', 'IBLOCK');

/**
 * Путь к значку добавления элемента. CIBlock использует указанный путь, если константа определена. Приведён штатный путь.
 *
 * Источник: classes/general/iblock.php.
 */
define('PANEL_ADD_ELEMENT_BTN', '/bitrix/images/iblock/icons/new_element.gif');

/**
 * Путь к значку редактирования элемента. CIBlock использует указанный путь, если константа определена. Приведён штатный путь.
 *
 * Источник: classes/general/iblock.php.
 */
define('PANEL_EDIT_ELEMENT_BTN', '/bitrix/images/iblock/icons/edit_element.gif');

/**
 * Путь к значку редактирования инфоблока. CIBlock использует указанный путь, если константа определена. Приведён штатный путь.
 *
 * Источник: classes/general/iblock.php.
 */
define('PANEL_EDIT_IBLOCK_BTN', '/bitrix/images/iblock/icons/edit_iblock.gif');

/**
 * Путь к значку просмотра истории элемента. CIBlock использует указанный путь, если константа определена. Приведён штатный путь.
 *
 * Источник: classes/general/iblock.php.
 */
define('PANEL_HISTORY_ELEMENT_BTN', '/bitrix/images/iblock/icons/history.gif');

/**
 * Путь к значку редактирования раздела. CIBlock использует указанный путь, если константа определена. Приведён штатный путь.
 *
 * Источник: classes/general/iblock.php.
 */
define('PANEL_EDIT_SECTION_BTN', '/bitrix/images/iblock/icons/edit_section.gif');

/**
 * Путь к значку добавления раздела. CIBlock использует указанный путь, если константа определена. Приведён штатный путь.
 *
 * Источник: classes/general/iblock.php.
 */
define('PANEL_ADD_SECTION_BTN', '/bitrix/images/iblock/icons/new_section.gif');
