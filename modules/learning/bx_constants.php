<?php
/** Версия главного модуля. Приведено историческое значение из примера в classes/general/clearnlesson.php. */
define('SM_VERSION', "11.0.12");

/** Дата выпуска главного модуля. Приведено историческое значение из примера в classes/general/clearnlesson.php. */
define('SM_VERSION_DATE', "2012-02-21 17:00:00");

/** Исторический пример идентификатора модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', 'learning');

/**
 * Кодировка сайта, которую экспорт курса использует при отсутствии явно заданной кодировки. Значение приведено как пример.
 * Источник: classes/general/export.php.
 */
define('SITE_CHARSET', 'UTF-8');

/**
 * Служебный флаг исполнения из cron. CLearnAccess учитывает сам факт определения при проверке доступа.
 * Источник: classes/general/clearnaccess.php.
 */
define('CRON_MODE', true);
