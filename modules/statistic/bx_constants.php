<?php
/** Признак использования буфера статистики. Код проверяет строгое равенство true. Источник: classes/general/statistic.php. */
define('BX_STATISTIC_BUFFER_USED', true);

/** Путь к исходному CSV базы IP. Приведён пример из закомментированного объявления в ip_tools.php. */
define('IP_DEFAULT_SOURCE_FILENAME', "/bitrix/modules/statistic/ip2country/ip-to-country.csv");

/** Тип исходной базы IP. Приведён пример из закомментированного объявления в ip_tools.php. */
define('IP_DEFAULT_SOURCE_TYPE', "ip-to-country.com");

/** Путь к файлу базы IP. Приведён пример из закомментированного объявления в ip_tools.php. */
define('IP_DB_FILENAME', "/bitrix/modules/statistic/ip2country/ip-to-country.db");

/** Путь к индексу базы IP. Приведён пример из закомментированного объявления в ip_tools.php. */
define('IP_IDX_FILENAME', "/bitrix/modules/statistic/ip2country/ip-to-country.idx");

/** Исторический пример идентификатора модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', "statistic");

/** Исторический пример разметки значка модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_ICON', "<a href=\"stat_list.php?lang=".LANG."\"><img src=\"/bitrix/images/statistic/statistic.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("STAT_MODULE_TITLE")."\" title=\"".GetMessage("STAT_MODULE_TITLE")."\"></a>");

/**
 * Сам факт определения отключает автоматический сбор статистики. Явный вызов Keep(true) обходит эту проверку.
 * Источник: classes/general/keepstatistic.php.
 */
define('STOP_STATISTICS', true);

/**
 * Сам факт определения отключает сбор в Keep(), включая вызов Keep(true).
 * Источник: classes/general/keepstatistic.php.
 */
define('NO_KEEP_STATISTIC', true);

/**
 * При определении пропускаются фоновые служебные операции статистики, которые проверяют этот флаг.
 * Источник: stat_tools.php, classes/general/statistic.php.
 */
define('NO_AGENT_STATISTIC', true);

/**
 * При значении Y сборщик обрабатывает статистическое событие, заданное глобальными переменными.
 * Источник: classes/general/keepstatistic.php.
 */
define('GENERATE_EVENT', 'Y');

/**
 * Сам факт определения пропускает проверку активности посетителя модулем статистики.
 * Источник: classes/general/statistic.php.
 */
define('STATISTIC_SKIP_ACTIVITY_CHECK', true);

/**
 * Путь к базе GeoIP для PHP-обработчика геолокации. Приведён пример.
 * Источник: tools/geoip_pure.php.
 */
define('GEOIP_DATABASE_FILE', '/path/to/GeoIP.dat');

/**
 * Режим открытия базы GeoIP. Без константы используется GEOIP_STANDARD.
 * Источник: tools/geoip_pure.php.
 */
define('GEOIP_MODE', 0);
