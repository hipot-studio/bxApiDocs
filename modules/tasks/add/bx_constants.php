<?php

/** Подсказки IDE по глобальным константам модуля tasks. */
// Константы CTasks и CTaskItem объявлены в классах, см. https://dev.1c-bitrix.ru/api_help/tasks/constants/index.php

/**
 * Ключ секции сессии для совместимых функций сохранения и чтения фильтра задач.
 * Источник: ../tools.php.
 */
define('TASKS_FILTER_SESSION_INDEX', 'FILTER');

/**
 * Служебный флаг совместимости при запросе через веб-сервис Outlook.
 * Источник: ../classes/general/taskwebservice.php.
 */
define('OLD_OUTLOOK_VERSION', true);
