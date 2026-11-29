<?php

/**
 * Подсказки IDE по глобальным константам Битрикс.
 * Сверено с исходниками главного модуля 26.1100.0.
 * Значения зависящих от установки или запроса констант приведены для примера.
 *
 * @link https://dev.1c-bitrix.ru/api_help/main/general/constants.php
 */

/**
 * @file
 * Путь от корня сайта к каталогу ядра Битрикс. Обычно /bitrix.
 */
define('BX_ROOT', '/bitrix');

/**
 * Путь от корня сайта к каталогу пользовательских файлов Битрикс.
 */
define('BX_PERSONAL_ROOT', BX_ROOT);

/**
 * При true включает служебный JavaScript композитного кеша в публичной части.
 */
define('ENABLE_HTML_STATIC_CACHE_JS', true);

/**
 * При true активирует обработку композитных страниц.
 */
define('USE_HTML_STATIC_CACHE', true);

/**
 * BX_MEMCACHE_CONNECTED
 */
define('BX_MEMCACHE_CONNECTED', true);

/**
 * Режим публичного AJAX-запроса. Ядро использует флаг при выводе панели и продлении сессии.
 */
define('PUBLIC_AJAX_MODE', true);

/**
 * CRYPT_MODE_ECB
 */
define('CRYPT_MODE_ECB', 0);

/**
 * CRYPT_MODE_CBC
 */
define('CRYPT_MODE_CBC', 1);

/**
 * BX_B_FILE_DIALOG_SCRIPT_LOADED
 */
define('BX_B_FILE_DIALOG_SCRIPT_LOADED', true);

/**
 * BX_SPREAD_SITES
 */
define('BX_SPREAD_SITES', 2);

/**
 * BX_SPREAD_DOMAIN
 */
define('BX_SPREAD_DOMAIN', 4);

/**
 * Режим пропорционального масштабирования с альтернативным расчётом размеров. Совместимая константа CFile.
 */
define('BX_RESIZE_IMAGE_PROPORTIONAL_ALT', 0);

/**
 * Режим пропорционального масштабирования с сохранением отношения сторон. Совместимая константа CFile.
 */
define('BX_RESIZE_IMAGE_PROPORTIONAL', 1);

/**
 * Масштабирование с обрезкой до заданных размеров. Совместимая константа CFile.
 */
define('BX_RESIZE_IMAGE_EXACT', 2);

/**
 * BX_AUTH_FORM
 */
define('BX_AUTH_FORM', true);

/**
 * BX_BUFFER_USED
 */
define('BX_BUFFER_USED', true);

/**
 * BX_BUFFER_SHUTDOWN
 */
define('BX_BUFFER_SHUTDOWN', true);

/**
 * BX_FORK_AGENTS_AND_EVENTS_FUNCTION_STARTED
 */
define('BX_FORK_AGENTS_AND_EVENTS_FUNCTION_STARTED', true);

/**
 * MODULE_NOT_FOUND
 */
define('MODULE_NOT_FOUND', 0);

/**
 * MODULE_INSTALLED
 */
define('MODULE_INSTALLED', 1);

/**
 * MODULE_DEMO
 */
define('MODULE_DEMO', 2);

/**
 * MODULE_DEMO_EXPIRED
 */
define('MODULE_DEMO_EXPIRED', 3);

/**
 * LICENSE_HASH
 */
define('LICENSE_HASH', md5('CONNECTION_TEST'));

/**
 * Устаревший модификатор UTF-8 для регулярных выражений. Ядро задаёт значение u.
 */
define('BX_UTF_PCRE_MODIFIER', 'u');

/**
 * Unix-права для создаваемых каталогов. По умолчанию 0755.
 */
define('BX_DIR_PERMISSIONS', 0755);

/**
 * US_SHARED_KERNEL_PATH
 */
define('US_SHARED_KERNEL_PATH', "/bitrix");

/**
 * Сервер обновлений. Значение зависит от клиента обновлений.
 * Источники: classes/general/update_client.php и classes/general/update_client_partner.php.
 */
define('DEFAULT_UPDATE_SERVER', "mysql.smn");

/**
 * US_CALL_TYPE
 */
define('US_CALL_TYPE', "ALL");

/**
 * US_BASE_MODULE
 */
define('US_BASE_MODULE', "main");

/**
 * Имя страницы контекстной справки для административного скрипта.
 */
define('HELP_FILE', "updates/index.php");

/**
 * UPDATE_SYSTEM_VERSION
 */
define('UPDATE_SYSTEM_VERSION', "11.0.12");

/**
 * __CUpdateOutputScript
 */
define('__CUpdateOutputScript', true);

/**
 * Версия главного модуля из classes/general/version.php.
 */
define('SM_VERSION', '26.1100.0');

/**
 * Дата выпуска главного модуля из classes/general/version.php.
 */
define('SM_VERSION_DATE', '2026-10-09 11:01:03');

/**
 * T_INCLUDE_RESULT_MODIFIER
 */
define('T_INCLUDE_RESULT_MODIFIER', 10001);

/**
 * T_INCLUDE_COMPONENTTEMPLATE
 */
define('T_INCLUDE_COMPONENTTEMPLATE', 10002);

/**
 * T_INCLUDE_COMPONENT
 */
define('T_INCLUDE_COMPONENT', 10003);

/**
 * T_INCLUDE_END
 */
define('T_INCLUDE_END', 10004);

/**
 * BX_WIZARD_WELCOME_ID
 */
define('BX_WIZARD_WELCOME_ID', "__welcome");

/**
 * BX_WIZARD_LICENSE_ID
 */
define('BX_WIZARD_LICENSE_ID', "__license");

/**
 * BX_WIZARD_SELECT_SITE_ID
 */
define('BX_WIZARD_SELECT_SITE_ID', "__select_site");

/**
 * BX_WIZARD_SELECT_GROUP_ID
 */
define('BX_WIZARD_SELECT_GROUP_ID', "__select_group");

/**
 * BX_WIZARD_SELECT_TEMPLATE_ID
 */
define('BX_WIZARD_SELECT_TEMPLATE_ID', "__select_template");

/**
 * BX_WIZARD_SELECT_SERVICE_ID
 */
define('BX_WIZARD_SELECT_SERVICE_ID', "__select_service");

/**
 * BX_WIZARD_SELECT_STRUCTURE_ID
 */
define('BX_WIZARD_SELECT_STRUCTURE_ID', "__select_structure");

/**
 * BX_WIZARD_START_INSTALL_ID
 */
define('BX_WIZARD_START_INSTALL_ID', "__start_install");

/**
 * BX_WIZARD_INSTALL_SITE_ID
 */
define('BX_WIZARD_INSTALL_SITE_ID', "__install_site");

/**
 * BX_WIZARD_INSTALL_TEMPLATE_ID
 */
define('BX_WIZARD_INSTALL_TEMPLATE_ID', "__install_template");

/**
 * BX_WIZARD_INSTALL_SERVICE_ID
 */
define('BX_WIZARD_INSTALL_SERVICE_ID', "__install_service");

/**
 * BX_WIZARD_INSTALL_STRUCTURE_ID
 */
define('BX_WIZARD_INSTALL_STRUCTURE_ID', "__install_structure");

/**
 * BX_WIZARD_FINISH_ID
 */
define('BX_WIZARD_FINISH_ID', "__finish");

/**
 * BX_WIZARD_CANCEL_ID
 */
define('BX_WIZARD_CANCEL_ID', "__install_cancel");

/**
 * ZIP_START_TIME
 */
define('ZIP_START_TIME', microtime(true));

/**
 * Включает постоянное соединение в совместимом драйвере MySQLi. Для D7 настройки соединения задаются через connections.
 */
define('DBPersistent', true);

/**
 * START_EXEC_EPILOG_AFTER_1
 */
define('START_EXEC_EPILOG_AFTER_1', microtime());

/**
 * START_EXEC_EVENTS_1
 */
define('START_EXEC_EVENTS_1', microtime());

/**
 * START_EXEC_EVENTS_2
 */
define('START_EXEC_EVENTS_2', microtime());

/**
 * START_EXEC_EPILOG_BEFORE_1
 */
define('START_EXEC_EPILOG_BEFORE_1', microtime(true));

/**
 * Флаг AJAX-режима административной части.
 */
define('ADMIN_AJAX_MODE', true);

/**
 * При true пролог пропускает штатные проверки доступа к странице. Определяется до пролога.
 */
define('NOT_CHECK_PERMISSIONS', true);

/**
 * При истинном значении пролог пропускает стандартный заголовок Content-Type для публичных страниц.
 */
define('STATISTIC_ONLY', true);

/**
 * START_EXEC_PROLOG_AFTER_1
 */
define('START_EXEC_PROLOG_AFTER_1', microtime(true));

/**
 * START_EXEC_PROLOG_AFTER_2
 */
define('START_EXEC_PROLOG_AFTER_2', microtime(true));

/**
 * START_EXEC_PROLOG_BEFORE_1
 */
define('START_EXEC_PROLOG_BEFORE_1', microtime(true));

/**
 * При true пролог требует авторизацию пользователя.
 */
define('NEED_AUTH', true);

/**
 * Признак административного раздела. Используется при инициализации контекста и пролога.
 */
define('ADMIN_SECTION', true);

/**
 * BX_PUBLIC_MODE
 */
define('BX_PUBLIC_MODE', 1);

/**
 * Исторический флаг из справочника для выбора адреса отправки форм авторизации на странице 404. Чтение флага в локальной копии ядра не найдено.
 */
define('AUTH_404', "Y");

/**
 * BX_URLREWRITE
 */
define('BX_URLREWRITE', true);

/**
 * Экранированный адрес для отправки форм. Пролог по умолчанию берёт адрес текущего запроса.
 */
define('POST_FORM_ACTION_URI', htmlspecialcharsbx(GetRequestUri()));

/**
 * BX_CHECK_SHORT_URI
 */
define('BX_CHECK_SHORT_URI', true);

/**
 * DEBUG_BACKTRACE_PROVIDE_OBJECT
 */
define('DEBUG_BACKTRACE_PROVIDE_OBJECT', 1);

/**
 * BITRIX_STATIC_PAGES
 */
define('BITRIX_STATIC_PAGES', true);

/**
 * Время начала исполнения в секундах Unix с дробной частью.
 */
define('START_EXEC_TIME', microtime(true));

/**
 * Признак входа в служебную часть пролога.
 */
define('B_PROLOG_INCLUDED', true);

/**
 * Совместимое имя идентификатора текущего сайта или языка административной части.
 */
define('LANG', 's1');

/**
 * Идентификатор текущего сайта в публичной части или код языка в административной.
 */
define('SITE_ID', 's1');

/**
 * Каталог текущего сайта из его настроек.
 */
define('SITE_DIR', '/');


/**
 * Кодировка из текущей культуры контекста.
 */
define('SITE_CHARSET', 'UTF-8');

/**
 * Формат даты из текущей культуры контекста.
 */
define('FORMAT_DATE', 'DD.MM.YYYY');

/**
 * Формат даты и времени из текущей культуры контекста.
 */
define('FORMAT_DATETIME', 'DD.MM.YYYY HH:MI:SS');

/**
 * Совместимый псевдоним SITE_DIR.
 */
define('LANG_DIR', SITE_DIR);

/**
 * Совместимый псевдоним SITE_CHARSET.
 */
define('LANG_CHARSET', SITE_CHARSET);

/**
 * Совместимый псевдоним LANGUAGE_ID.
 */
define('LANG_ADMIN_LID', LANGUAGE_ID);

/**
 * Язык текущего контекста. В публичной части обычно берётся из настроек сайта.
 */
define('LANGUAGE_ID', 'ru');

/**
 * Служебная отметка выполнения инициализации главного модуля.
 */
define('BX_STARTED', true);

/**
 * При true пропускается продление сессии в прологе.
 */
define('BX_SKIP_SESSION_EXPAND', true);

/**
 * Идентификатор выбранного шаблона сайта.
 */
define('SITE_TEMPLATE_ID', '.default');

/**
 * Путь от корня сайта к каталогу выбранного шаблона.
 */
define('SITE_TEMPLATE_PATH', BX_PERSONAL_ROOT.'/templates/'.SITE_TEMPLATE_ID);

/**
 * Сам факт определения останавливает сбор статистики в модуле statistic.
 */
define('NO_KEEP_STATISTIC', true);

/**
 * Сам факт определения отключает ежедневные служебные операции модуля statistic.
 */
define('NO_AGENT_STATISTIC', true);

/**
 * При true CAgent::CheckAgents пропускает автоматический запуск агентов.
 */
define('NO_AGENT_CHECK', true);

/**
 * При true менеджер почтовых событий пропускает проверку очереди.
 */
define('DisableEventsCheck', true);

/**
 * ADMIN_MODULE_NAME
 */
define('ADMIN_MODULE_NAME', 'main');

/**
 * AM_PM_NONE
 */
define('AM_PM_NONE', false);

/**
 * AM_PM_UPPER
 */
define('AM_PM_UPPER', 1);

/**
 * AM_PM_LOWER
 */
define('AM_PM_LOWER', 2);

/**
 * если указано значение true, то запускается упрощенный мастер установки
 */
define('SHORT_INSTALL', true);

/**
 * Историческая отметка завершения проверки окружения установщиком.
 */
define('SHORT_INSTALL_CHECK', true);

/**
 * Если true - подключение к базе данных будет автоматически устанавливаться при первом запросе через API-функции.
 */
define('DELAY_DB_CONNECT', true);

/**
 * Ключ лицензии. Для получения в коде используется Application::getLicense()->getKey().
 */
define('LICENSE_KEY', 'DEMO');

/**
 * При true запрос обрабатывается как обращение к публичному скрипту инструментов.
 */
define('BX_PUBLIC_TOOLS', true);

/**
 * Имя сервера из настроек текущего сайта. Если сайт не определён, пролог подставляет пустую строку.
 *
 * Источник: include.php.
 */
define('SITE_SERVER_NAME', '');

/**
 * Адрес или список адресов через запятую для уведомлений об ошибках через SendError и при ошибке соединения с БД.
 *
 * Источник: tools.php, classes/general/database.php.
 */
define('ERROR_EMAIL', 'admin@example.com');

/**
 * Абсолютный путь к файлу для AddMessage2Log и стандартного файлового логгера.
 *
 * Источник: lib/diag/loggerfactory.php.
 */
define('LOG_FILENAME', '/var/log/bitrix/main.log');

/**
 * Отключает автоматический сбор статистики при определении константы. Явный вызов CStatistics::Keep(true) может собрать статистику.
 *
 * Источник: ../statistic/classes/general/keepstatistic.php.
 */
define('STOP_STATISTICS', true);

/**
 * Сам факт определения константы останавливает сбор данных монитором производительности.
 *
 * Источник: ../perfmon/classes/general/keeper.php.
 */
define('PERFMON_STOP', true);

/**
 * Ограничивает отправку почты. Mail::send сверяет с константой поле TO, содержащее получателя.
 *
 * Источник: lib/mail/mail.php.
 */
define('ONLY_EMAIL', 'admin@example.com');

/**
 * Отмечает запуск из cron. При разделении агентов CAgent выбирает непериодические агенты, а почтовая очередь может обрабатываться из cron.
 *
 * Источник: classes/general/agent.php, lib/mail/eventmanager.php.
 */
define('BX_CRONTAB', true);

/**
 * Unix-права для создаваемых файлов. Ядро использует 0644 по умолчанию.
 *
 * Источник: include/constants.php.
 */
define('BX_FILE_PERMISSIONS', 0644);

/**
 * Исторический флаг безопасного режима по документации. Чтение флага в локальном ядре 26.1100.0 не найдено.
 */
define('SM_SAFE_MODE', true);

/**
 * Список имён индексных файлов через пробел для GetDirIndex. Порядок задаёт приоритет поиска.
 *
 * Источник: tools.php.
 */
define('DIRECTORY_INDEX', 'index.php index.html index.htm index.phtml default.html index.php3');

/**
 * Движок таблиц MySQL для установщика и процедур обновления. Приведено примерное значение.
 *
 * Источник: classes/general/update_client_partner.php.
 */
define('MYSQL_TABLE_TYPE', 'InnoDB');

/**
 * При true GetPagePath, CMain::GetCurPage и CMain::GetCurPageParam по умолчанию
 * возвращают путь без имени индексного файла. Явный аргумент имеет приоритет.
 *
 * Источник: tools.php, classes/general/main.php.
 */
define('BX_DISABLE_INDEX_PAGE', true);

/**
 * Отключает сбор стека вызовов при трассировке SQL. Проверяется факт определения константы.
 *
 * Источник: classes/general/database.php.
 */
define('BX_NO_SQL_BACKTRACE', true);

/**
 * Размер группы идентификаторов пользователей для построения тегов кеша карточек USER_CARD_.
 *
 * Источник: include/constants.php, classes/general/user.php.
 */
define('TAGGED_user_card_size', 100);

/**
 * Если константа определена, Application пропускает сброс PHP-акселератора.
 *
 * Источник: lib/application.php.
 */
define('BX_NO_ACCELERATOR_RESET', true);

/**
 * Признак UTF-8. Ядро определяет true, если значение не задано при настройке соединения.
 *
 * Источник: include/constants.php.
 */
define('BX_UTF', true);

/**
 * Имя параметра запроса с идентификатором AJAX-компонента.
 *
 * Источник: include/constants.php, ajax_tools.php.
 */
define('BX_AJAX_PARAM_ID', 'bxajaxid');

/**
 * Включает разделение запуска агентов и обработку почтовой очереди через cron. По умолчанию зависит от наличия BX_CRONTAB.
 *
 * Источник: include/constants.php, classes/general/agent.php, lib/mail/eventmanager.php.
 */
define('BX_CRONTAB_SUPPORT', defined('BX_CRONTAB'));

/**
 * Признак включённого управляемого кеша компонентов. Ядро устанавливает его при разрешающей настройке component_managed_cache_on.
 *
 * Источник: include.php.
 */
define('BX_COMP_MANAGED_CACHE', true);

/**
 * Запрашивает режим чтения для обработчика сессии при выборе его настроек.
 *
 * Источник: lib/session/sessionconfigurationresolver.php.
 */
define('BX_SECURITY_SESSION_READONLY', true);

/**
 * Включает виртуальную сессию для текущего запроса.
 *
 * Источник: lib/session/sessionconfigurationresolver.php.
 */
define('BX_SECURITY_SESSION_VIRTUAL', true);

/**
 * Отключает разделённый режим хранения сессии для текущего запроса.
 *
 * Источник: lib/session/sessionconfigurationresolver.php.
 */
define('BX_FORCE_DISABLE_SEPARATED_SESSION_MODE', true);

/**
 * Отмечает начало завершения публичной страницы в служебном эпилоге.
 *
 * Источник: include/epilog_after.php.
 */
define('B_EPILOG_INCLUDED', true);

/**
 * Отмечает, что CMain дошёл до обработки OnAfterEpilog.
 *
 * Источник: classes/general/main.php.
 */
define('BX_WITH_ON_AFTER_EPILOG', true);

/**
 * Отмечает вход в CAgent::CheckAgents.
 *
 * Источник: classes/general/agent.php.
 */
define('BX_CHECK_AGENT_START', true);

/**
 * Метка времени перед автоматическим запуском агентов.
 *
 * Источник: classes/general/agent.php.
 */
define('START_EXEC_AGENTS_1', microtime(true));

/**
 * Метка времени после завершения автоматического запуска агентов.
 *
 * Источник: classes/general/agent.php.
 */
define('START_EXEC_AGENTS_2', microtime(true));

/**
 * Метка завершения служебной части пролога.
 *
 * Источник: include/prolog_before.php.
 */
define('START_EXEC_PROLOG_BEFORE_2', microtime(true));

/**
 * Пролог пропускает проверку прав доступа к файлу страницы при true.
 *
 * Источник: include.php.
 */
define('NOT_CHECK_FILE_PERMISSIONS', true);

/**
 * Время кеширования сайтов и языков в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_lang', 3600);

/**
 * Время кеширования настроек модулей в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_option', 3600);

/**
 * Время кеширования почтовых событий в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_event', 3600);

/**
 * Время кеширования агентов в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_agent', 3600);

/**
 * Время кеширования меню в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_menu', 3600);

/**
 * Время кеширования файлов в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_file', 3600);

/**
 * Время кеширования пользовательских полей в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_user_field', 3600);

/**
 * Время кеширования вариантов списков пользовательских полей в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_user_field_enum', 3600);

/**
 * Время кеширования рейтингов в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_rating', 3600);

/**
 * Время кеширования голосов рейтинга в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_rating_vote', 86400);

/**
 * Время кеширования проверок доступа пользователя в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_user_access_check', 3600);

/**
 * Время кеширования счётчиков пользователей в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_user_counter', 3600);

/**
 * Время кеширования смайлов в секундах.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_smile', 31536000);

/**
 * Размер группы записей файлов для кеша.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_file_bucket_size', 100);

/**
 * Размер группы записей рейтингов для кеша.
 *
 * Источник: include/constants.php.
 */
define('CACHED_b_rating_bucket_size', 100);
