<?php

/**
 * Подсказки IDE по глобальным константам модуля fileman.
 */

/** Идентификатор шаблона, переданный при инициализации редактора. Источник: classes/general/editor_utils.php. */
define('SITE_TEMPLATE_ID', $arParams['siteTemplateId']);

/** Отметка подключения клиентского файлового диалога медиабиблиотеки. Проверяется наличие константы. */
define('BX_B_MEDIALIB_SCRIPT_LOADED', true);

/** Истинное значение включает отладочный вывод файлового менеджера. Объявление false в локальном fileman.php закомментировано. */
define('DEBUG_FILE_MAN', false);

/** TTL кеша количества стикеров. false выключает кеш; пример TTL в fileman.php закомментирован. */
define('CACHED_stickers_count', 36000000);

/**
 * ADMIN_MODULE_NAME
 */
define('ADMIN_MODULE_NAME', "fileman");

/**
 * ADMIN_MODULE_ICON
 */
define('ADMIN_MODULE_ICON', "<a href=\"/bitrix/admin/fileman_admin.php?lang=".LANG."\"><img src=\"/bitrix/images/fileman/fileman.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("FILEMAN_ICON_ALT")."\" title=\"".GetMessage("FILEMAN_ICON_ALT")."\"></a>");

/**
 * Префикс пути к изображениям на отдельном сервере. Файловое поле распознаёт путь с этим префиксом без проверки локального файла. Значение приведено как пример.
 *
 * Источник: classes/general/file_input.php.
 */
define('BX_IMG_SERVER', 'https://images.example.com/');
