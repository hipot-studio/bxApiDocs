<?php

/**
 * Подсказки IDE по глобальным константам, используемым модулем sale.
 * Значения, зависящие от настроек или запроса, приведены для примера.
 */

/**
 * Сервер загрузки файла местоположений в классическом импорте.
 * Источник: general/location_import.php.
 */
	/** @var array $arParams */
define('DLSERVER', $arParams['DLSERVER']);

/**
 * Порт сервера загрузки местоположений.
 */
define('DLPORT', $arParams['DLPORT']);

/**
 * Путь к файлу местоположений на сервере загрузки.
 */
define('DLPATH', $arParams['DLPATH']);

/**
 * Способ загрузки файла местоположений из настроек импорта.
 */
define('DLMETHOD', $arParams['DLMETHOD']);

/**
 * Имя локального архива местоположений, вычисляемое при импорте.
 */
define('DLZIPFILE', $arParams["DLZIPFILE"]);

/**
 * Время шага работы с архивом местоположений в секундах.
 */
	/** @var int $step_length */
define('ZIP_STEP_LENGTH', $step_length);

/**
 * Время шага импорта местоположений в секундах.
 */
define('LOC_STEP_LENGTH', $step_length);

/**
 * COLUMNS_COUNT_FOR_SIMPLE_TEMPLATE
 */
define('COLUMNS_COUNT_FOR_SIMPLE_TEMPLATE', 3);

/**
 * PATH_TO_MOBILE_REPORTS
 */
define('PATH_TO_MOBILE_REPORTS', '/bitrix/admin/mobile/sale_reports_view.php');

/**
 * FPDF_FONTPATH
 */
define('FPDF_FONTPATH', $_SERVER["DOCUMENT_ROOT"]."/bitrix/fonts/");

/**
 * tFPDF_VERSION
 */
define('tFPDF_VERSION', '1.24');

/**
 * _TTF_MAC_HEADER
 */
define('_TTF_MAC_HEADER', false);

/**
 * GF_WORDS
 */
define('GF_WORDS', (1 << 0));

/**
 * GF_SCALE
 */
define('GF_SCALE', (1 << 3));

/**
 * GF_MORE
 */
define('GF_MORE', (1 << 5));

/**
 * GF_XYSCALE
 */
define('GF_XYSCALE', (1 << 6));

/**
 * GF_TWOBYTWO
 */
define('GF_TWOBYTWO', (1 << 7));

/**
 * Время блокировки внутреннего счёта пользователя в секундах.
 * Применяется положительное целое значение. Источник: general/user.php.
 */
define('SALE_TIME_LOCK_USER', 600);

/**
 * NO_KEEP_STATISTIC
 */
define('NO_KEEP_STATISTIC', true);

/**
 * NO_AGENT_STATISTIC
 */
define('NO_AGENT_STATISTIC', true);

/**
 * NO_AGENT_CHECK
 */
define('NO_AGENT_CHECK', true);

/**
 * NOT_CHECK_PERMISSIONS
 */
define('NOT_CHECK_PERMISSIONS', true);

/**
 * Истинное значение включает отладочное журналирование в классической корзине
 * и истории изменений заказа. Источники: general/basket.php, mysql/order_change.php.
 */
define('SALE_DEBUG', false);

/**
 * Количество регулярных оплат в одной порции обработки.
 */
define('SALE_PROC_REC_NUM', 3);

/**
 * Число попыток регулярной оплаты. Код создания записи использует 3 при отсутствии константы.
 */
define('SALE_PROC_REC_ATTEMPTS', 3);

/**
 * Интервал до повторной попытки регулярной оплаты в секундах.
 */
define('SALE_PROC_REC_TIME', 43200);

/**
 * Период запуска обработки регулярных оплат в секундах.
 */
define('SALE_PROC_REC_FREQUENCY', 7200);

/**
 * SALE_REPORT_OWNER_ID
 */
define('SALE_REPORT_OWNER_ID', 'sale');

/**
 * Служебный флаг кеширования сведений об изменениях заказов для обмена с 1С.
 * В точках записи проверяется наличие константы. Источники: mysql/order.php, lib/order.php.
 */
define('CACHED_b_sale_order', 3600*24);

/**
 * Число знаков после запятой при округлении сумм и количества в расчётах магазина.
 */
define('SALE_VALUE_PRECISION', 4);

/**
 * Число знаков после запятой при форматировании веса в компонентах магазина.
 */
define('SALE_WEIGHT_PRECISION', 3);

/**
 * При значении Y каталог применяет фильтрацию к разделам административного меню магазина.
 * Источник: ../catalog/general/admin.php.
 */
define('BX_SALE_MENU_CATALOG_CLEAR', 'Y');

/**
 * Кодировка из настроек платёжной системы. Устанавливается при вызове обработчика.
 * Источник: lib/paysystem/baseservicehandler.php.
 */
define('BX_SALE_ENCODING', 'ENCODING');

/**
 * ADMIN_MODULE_NAME
 */
define('ADMIN_MODULE_NAME', "sale");

/**
 * ADMIN_MODULE_ICON
 */
define('ADMIN_MODULE_ICON', "<a href=\"/bitrix/admin/sale_order.php?lang=".LANG."\"><img src=\"/bitrix/images/sale/sale.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("SALE_ICON_TITLE")."\" title=\"".GetMessage("SALE_ICON_TITLE")."\"></a>");



/**
 * Служебный признак инициализации обработчиков доставки классического API. Проверяется наличие константы.
 *
 * Источник: general/delivery_handler.php.
 */
define('SALE_DH_INITIALIZED', true);

/**
 * Хост и необязательный путь альтернативного источника файлов местоположений. Импортёр сам добавляет схему http:// и имя файла. Значение приведено как пример.
 *
 * Источник: lib/location/import/importprocess.php.
 */
define('SALE_LOCATIONS_IMPORT_SOURCE_URL', 'locations.example.com');

/**
 * При определении пропускает чтение кеша клиентом дополнительных служб доставки.
 *
 * Источник: handlers/delivery/additional/restclient.php.
 */
define('SALE_HANDLERS_DLV_ADD_SKIP_CACHE', true);

/**
 * При определении отключает кеш данных дополнительных служб доставки.
 *
 * Источник: handlers/delivery/additional/cache.php.
 */
define('SALE_HNDL_DLV_ADD_CACHE_DISABLE', true);

/**
 * При определении включает журналирование ошибок расчёта стоимости доставки.
 *
 * Источник: handlers/delivery/additional/restclient.php.
 */
define('SALE_HANDLERS_DLV_ADD_LOG_PRICE_ERRORS', true);

/**
 * При определении включает журналирование ошибок REST дополнительных служб доставки.
 *
 * Источник: handlers/delivery/additional/restclient.php.
 */
define('SALE_HANDLERS_DLV_ADD_LOG_REST_ERRORS', true);

/**
 * При определении включает журналирование ошибок действия дополнительной службы доставки.
 *
 * Источник: handlers/delivery/additional/restclient.php.
 */
define('SALE_HANDLERS_DLV_ADD_LOG_ACTIONS_ERRORS', true);

/**
 * Используется AJAX-скриптом оформления заказа перед подключением пролога для отключения автоматического сбора статистики.
 *
 * Источник: install/components/bitrix/sale.order.ajax/ajax.php.
 */
define('STOP_STATISTICS', true);

/**
 * AJAX-скрипт оформления заказа задаёт этот флаг, чтобы пропустить проверку почтовой очереди.
 *
 * Источник: install/components/bitrix/sale.order.ajax/ajax.php.
 */
define('DisableEventsCheck', true);

/**
 * Флаг показа сообщения модуля security в AJAX-скрипте оформления заказа.
 *
 * Источник: install/components/bitrix/sale.order.ajax/ajax.php.
 */
define('BX_SECURITY_SHOW_MESSAGE', true);
