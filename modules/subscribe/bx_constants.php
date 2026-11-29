<?php
/** Исторический пример идентификатора модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', "subscribe");

/** Исторический пример разметки значка модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_ICON', "<a href=\"/bitrix/admin/posting_admin.php?lang=".LANG."\"><img src=\"/bitrix/images/subscribe/subscribe.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\"".GetMessage("subscr_prolog_title")."\" title=\"".GetMessage("subscr_prolog_title")."\"></a>");

/**
 * Кодировка сайта, которую рассылка использует при отсутствии MSG_CHARSET у выпуска. Значение приведено как пример.
 * Источник: classes/general/posting.php.
 */
define('SITE_CHARSET', 'UTF-8');
