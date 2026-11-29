<?php
/**
 * Служебная строка исходных настроек сбора статистики SQL, кеша и включаемых файлов, разделённых |. Источник: classes/general/keeper.php.
 */
define('PERFMON_STARTED', $DB->ShowSqlStat."|".\Bitrix\Main\Data\Cache::getShowCacheStat()."|".$APPLICATION->ShowIncludeStat);

/**
 * Токен ключевого слова SQL. Источник: classes/general/sql_format.php.
 */
define('T_KEYWORD', 400);

/**
 * Путь к файлу отладки. Классы SQL-профилирования задают debug.trc в корне сайта при отсутствии константы.
 */
define('LOG_FILENAME', $_SERVER["DOCUMENT_ROOT"]."/debug.trc");

/**
 * Останавливает штатный запуск монитора в OnPageStart. Проверяется факт определения.
 * Источник: classes/general/keeper.php.
 * @link https://dev.1c-bitrix.ru/api_help/main/general/constants.php
 */
define('PERFMON_STOP', true);

/** Резервный код токена необрабатываемого символа, если PHP его не определил. Источник: classes/general/sql_format.php. */
define('T_BAD_CHARACTER', 401);

/** Резервный код токена символа, если PHP его не определил. Источник: classes/general/sql_format.php. */
define('T_CHARACTER', 402);
