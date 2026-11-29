<?php
/** TTL кеша опросов, каналов и прав. В классических методах false отключает кеш. Значение 3600 приведено в закомментированном объявлении include.php. */
define('VOTE_CACHE_TIME', 3600);

/** Код диаграммы по умолчанию для вопросов. Значение histogram приведено в закомментированном объявлении include.php. */
define('VOTE_DEFAULT_DIAGRAM_TYPE', "histogram");

/** Исторический пример идентификатора модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', "vote");

/** Исторический пример разметки значка модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_ICON', "<a href=\"vote_list.php?lang=".LANGUAGE_ID."\"><img src=\"/bitrix/images/vote/vote.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("VOTE_MODULE_TITLE")."\" title=\"".GetMessage("VOTE_MODULE_TITLE")."\"></a>");

/**
 * Контроллер опросов определяет флаг при подготовке AJAX-ответа, если флаг ещё отсутствует.
 * Источник: lib/base/controller.php.
 */
define('PUBLIC_AJAX_MODE', true);

/**
 * Каталог временных файлов. При определении флага редактор вопросов пропускает добавление относительного временного пути к загруженному изображению. Приведён пример.
 * Источник: install/components/bitrix/voting.admin.question.edit/class.php.
 */
define('BX_TEMPORARY_FILES_DIRECTORY', '/path/to/temporary/files');
