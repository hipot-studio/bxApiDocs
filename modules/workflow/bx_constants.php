<?php
/** Исторический пример идентификатора модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', "workflow");

/** Исторический пример разметки значка модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_ICON', "<a href=\"workflow_list.php?lang=".LANG."\"><img src=\"/bitrix/images/workflow/workflow.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("FLOW_MODULE_TITLE")."\" title=\"".GetMessage("FLOW_MODULE_TITLE")."\"></a>");

/**
 * Идентификатор сайта, который документооборот использует при построении ссылок на документы и проверке прав на файл. Приведён пример.
 * Источник: classes/general/workflow.php.
 */
define('SITE_ID', 's1');

/**
 * Код языка текущей страницы, который добавляется к административным ссылкам документооборота. Приведён пример.
 * Источник: classes/general/workflow.php.
 */
define('LANGUAGE_ID', 'ru');
