<?php

/**
 * Подсказки IDE по глобальным константам каталога.
 * Значения, зависящие от конфигурации, приведены для примера.
 */

/**
 * Оператор равенства в дереве условий.
 */
define('BT_COND_LOGIC_EQ', 0);						// = (equal);

// BT_COND_LOGIC_NOT_EQ
define('BT_COND_LOGIC_NOT_EQ', 1);					// != (not equal);

// BT_COND_LOGIC_GR
define('BT_COND_LOGIC_GR', 2);						// > (great);

// BT_COND_LOGIC_LS
define('BT_COND_LOGIC_LS', 3);						// < (less);

// Больше или равно.
define('BT_COND_LOGIC_EGR', 4);

// Меньше или равно.
define('BT_COND_LOGIC_ELS', 5);

// BT_COND_LOGIC_CONT
define('BT_COND_LOGIC_CONT', 6);

// BT_COND_LOGIC_NOT_CONT
define('BT_COND_LOGIC_NOT_CONT', 7);

// BT_COND_MODE_DEFAULT
define('BT_COND_MODE_DEFAULT', 0);

// BT_COND_MODE_PARSE
define('BT_COND_MODE_PARSE', 1);

// BT_COND_MODE_GENERATE
define('BT_COND_MODE_GENERATE', 2);

// BT_COND_MODE_SQL
define('BT_COND_MODE_SQL', 3);

// BT_COND_MODE_SEARCH
define('BT_COND_MODE_SEARCH', 4);

// BT_COND_BUILD_CATALOG
define('BT_COND_BUILD_CATALOG', 0);

// BT_COND_BUILD_SALE
define('BT_COND_BUILD_SALE', 1);

// BT_COND_BUILD_SALE_ACTIONS
define('BT_COND_BUILD_SALE_ACTIONS', 2);

/** Истинное значение включает импорт CSV в один проход. Источник: load_import/csv_new_run.php. */
define('CATALOG_LOAD_NO_STEP', true);

// CATALOG_PATH2EXPORTS
define('CATALOG_PATH2EXPORTS', '/bitrix/php_interface/include/catalog_export/');

// CATALOG_PATH2EXPORTS_DEF
define('CATALOG_PATH2EXPORTS_DEF', '/bitrix/modules/catalog/load/');

// CATALOG_DEFAULT_EXPORT_PATH
define('CATALOG_DEFAULT_EXPORT_PATH', '/bitrix/catalog_export/');

// CATALOG_PATH2IMPORTS
define('CATALOG_PATH2IMPORTS', '/bitrix/php_interface/include/catalog_import/');

// CATALOG_PATH2IMPORTS_DEF
define('CATALOG_PATH2IMPORTS_DEF', '/bitrix/modules/catalog/load_import/');

// YANDEX_SKU_EXPORT_ALL
define('YANDEX_SKU_EXPORT_ALL', 1);

// YANDEX_SKU_EXPORT_MIN_PRICE
define('YANDEX_SKU_EXPORT_MIN_PRICE', 2);

// YANDEX_SKU_EXPORT_PROP
define('YANDEX_SKU_EXPORT_PROP', 3);

// YANDEX_SKU_TEMPLATE_PRODUCT
define('YANDEX_SKU_TEMPLATE_PRODUCT', 1);

// YANDEX_SKU_TEMPLATE_OFFERS
define('YANDEX_SKU_TEMPLATE_OFFERS', 2);

// YANDEX_SKU_TEMPLATE_CUSTOM
define('YANDEX_SKU_TEMPLATE_CUSTOM', 3);

// EXPORT_VERSION_OLD
define('EXPORT_VERSION_OLD', 1);

// EXPORT_VERSION_NEW
define('EXPORT_VERSION_NEW', 2);

/** Устаревший идентификатор обычной скидки. См. CCatalogDiscount::ENTITY_ID. */
define('DISCOUNT_TYPE_STANDART', 0);

/** Устаревший идентификатор накопительной скидки. См. CCatalogDiscountSave::ENTITY_ID. */
define('DISCOUNT_TYPE_SAVE', 1);

/** Устаревший номер формата скидки. См. CCatalogDiscount::OLD_FORMAT. */
define('CATALOG_DISCOUNT_OLD_VERSION', 1);

/** Устаревший номер формата скидки. См. CCatalogDiscount::CURRENT_FORMAT. */
define('CATALOG_DISCOUNT_NEW_VERSION', 2);

// BX_CATALOG_FILENAME_REG
define('BX_CATALOG_FILENAME_REG', '/[^a-zA-Z0-9\s!#\$%&\(\)\[\]\{\}+\.;=@\^_\~\/\\\\\-]/i');

// CONTRACTOR_INDIVIDUAL
define('CONTRACTOR_INDIVIDUAL', 1);

// CONTRACTOR_JURIDICAL
define('CONTRACTOR_JURIDICAL', 2);

// DOC_ARRIVAL
define('DOC_ARRIVAL', 'A');

// DOC_MOVING
define('DOC_MOVING', 'M');

// DOC_RETURNS
define('DOC_RETURNS', 'R');

// DOC_DEDUCT
define('DOC_DEDUCT', 'D');

// DOC_INVENTORY
define('DOC_INVENTORY', 'I');

/** Порог сравнения дробных значений. Используется, в частности, для коэффициента единицы измерения. */
define('CATALOG_VALUE_EPSILON', 1e-6);

/** Точность расчёта и округления цены по умолчанию. Источник: lib/product/price/calculation.php. */
define('CATALOG_VALUE_PRECISION', 2);

/** Время кеширования по умолчанию в секундах. Источник: general/cataloggroup.php. */
define('CATALOG_CACHE_DEFAULT_TIME', 10_800);

// NO_KEEP_STATISTIC
define('NO_KEEP_STATISTIC', true);

// NOT_CHECK_PERMISSIONS
define('NOT_CHECK_PERMISSIONS', true);

// BX_CAT_CRON
define('BX_CAT_CRON', true);

// NO_AGENT_CHECK
define('NO_AGENT_CHECK', true);

// STOP_STATISTICS
define('STOP_STATISTICS', true);

// BX_SECURITY_SHOW_MESSAGE
define('BX_SECURITY_SHOW_MESSAGE', true);

// CATALOG_NEW_OFFERS_IBLOCK_NEED
define('CATALOG_NEW_OFFERS_IBLOCK_NEED', '-1');

// B_ADMIN_IBLOCK_CATALOGS
define('B_ADMIN_IBLOCK_CATALOGS', 1);

// B_ADMIN_IBLOCK_CATALOGS_LIST
define('B_ADMIN_IBLOCK_CATALOGS_LIST', false);

// ADMIN_MODULE_NAME
define('ADMIN_MODULE_NAME', 'catalog');

// ADMIN_MODULE_ICON
define('ADMIN_MODULE_ICON', '<a href="/bitrix/admin/cat_index.php?lang='.LANGUAGE_ID.'"><img src="/bitrix/images/catalog/catalog.gif" width="48" height="48" border="0" alt="'.GetMessage('CATALOG_ICON_TITLE').'" title="'.GetMessage('CATALOG_ICON_TITLE').'"></a>');

/**
 * Флаг запуска экспорта профиля в один проход. Устанавливается в PreGenerateExport().
 *
 * Источник: general/catalog_export.php.
 */
define('CATALOG_EXPORT_NO_STEP', true);

/**
 * Задаёт время кеширования в секундах для методов каталога, которые проверяют эту константу. Пример равен CATALOG_CACHE_DEFAULT_TIME.
 *
 * Источник: general/cataloggroup.php, general/product.php.
 */
define('CATALOG_CACHE_TIME', 10_800);

/**
 * Истинное значение отключает кеш типов цен и кеш правил округления в соответствующих методах.
 *
 * Источник: general/cataloggroup.php, lib/product/price.php.
 */
define('CATALOG_SKIP_CACHE', true);

/**
 * Включает заполнение совместимых глобальных переменных каталога. В include.php проверяется строгое равенство строке Y.
 *
 * Источник: include.php.
 */
define('CATALOG_GLOBAL_VARS', 'Y');

/**
 * Размер пакета идентификаторов при чтении товаров. REST-сервис использует 100 при отсутствии константы.
 *
 * Источник: lib/Internal/Service/Rest/ProductService.php, general/admin_tools.php.
 */
define('CATALOG_PAGE_SIZE', 100);

/**
 * Путь конфигурации контейнера каталога. Значение приведено как пример формата; ContainerBuilder ищет существующий файл.
 *
 * Источник: lib/v2/IoC/ContainerBuilder.php.
 */
define('CATALOG_CONTAINER_PATH', 'modules/catalog/.dependencies.php');

/**
 * При определении константы импорт из 1С переименовывает предыдущий каталог импорта и сохраняет его содержимое.
 *
 * Источник: install/components/bitrix/catalog.import.1c/class.php.
 */
define('BX_CATALOG_IMPORT_1C_PRESERVE', true);

/**
 * Признак удаления модуля. Код административного меню проверяет факт определения.
 *
 * Источник: general/admin.php.
 */
define('BX_CATALOG_UNINSTALLED', true);

/**
 * При значении Y каталог применяет фильтрацию к разделам административного меню магазина.
 *
 * Источник: general/admin.php.
 */
define('BX_SALE_MENU_CATALOG_CLEAR', 'Y');
