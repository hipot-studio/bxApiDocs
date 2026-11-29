<?php

/**
 * Подсказки IDE по глобальным константам модуля search.
 * @link https://dev.1c-bitrix.ru/api_help/search/constants.php
 */

/** Время начала исполнения в секундах Unix с дробной частью. Источник: classes/general/search.php. */
define('START_EXEC_TIME', getmicrotime());

/** TTL управляемого кеша тегов. false выключает кеш. Справочник указывает 3600 секунд, в локальном include.php объявление закомментировано. */
define('CACHED_b_search_tags', 3600);

/** Порог длины маски для кеширования списка тегов. Справочник указывает 2, в локальном include.php объявление закомментировано. */
define('CACHED_b_search_tags_len', 2);

/** Версия формата поискового индекса. При обнаружении b_search_stem код выбирает 2, иначе 1. */
define('BX_SEARCH_VERSION', 1);

/**
 * ADMIN_MODULE_NAME
 */
define('ADMIN_MODULE_NAME', "search");

/**
 * ADMIN_MODULE_ICON
 */
define('ADMIN_MODULE_ICON', "<img src=\"/bitrix/images/search/search.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("SEARCH_PROLOG_ALT")."\" title=\"".GetMessage("SEARCH_PROLOG_ALT")."\">");

/**
 * Служебная отметка полной переиндексации из CLI. Устанавливается командой search:reindex.
 *
 * Источник: lib/Cli/ReindexCommand.php.
 */
define('BX_SEARCH_FULL_REINDEXING', true);

/**
 * Если константа определена, расчёт релевантности использует TF_SUM вместо STEM_COUNT.
 *
 * Источник: classes/general/search.php.
 */
define('search_range_by_sum_tf', true);

/**
 * Дополнительные стоп-слова русской морфологии через запятую.
 *
 * Источник: tools/ru/stemming.php.
 */
define('STEMMING_STOP_RU', '');

/**
 * Дополнительные стоп-слова английской морфологии через запятую.
 *
 * Источник: tools/en/stemming.php.
 */
define('STEMMING_STOP_EN', '');

/**
 * Дополнительные стоп-слова немецкой морфологии через запятую.
 *
 * Источник: tools/de/stemming.php.
 */
define('STEMMING_STOP_DE', '');
