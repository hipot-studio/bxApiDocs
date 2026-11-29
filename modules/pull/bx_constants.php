<?php

/**
 * Подсказки IDE по глобальным константам модуля pull.
 * PULL_REVISION — историческое объявление из include.php. Код конфигурации и сообщений использует PULL_REVISION_WEB и PULL_REVISION_MOBILE; их объявления в локальной копии не найдены.
 */

/** Флаг отключения сбора статистики. В локальном ajax_hit_before.php объявление закомментировано. */
define('NO_KEEP_STATISTIC', "Y");

/** Наличие константы пропускает повторную инициализацию клиента. Источники: ajax_hit.php, classes/general/pull_options.php. */
define('BX_PULL_SKIP_INIT', true);

/** Историческая ревизия клиента. Объявление в include.php закомментировано. */
define('PULL_REVISION', 14);

/**
 * Наличие константы отключает использование localStorage в клиентской конфигурации.
 *
 * Источник: ajax_hit.php.
 */
define('BX_PULL_SKIP_LS', true);

/**
 * При определении запрещает WebSocket в совместимой конфигурации клиента.
 *
 * Источник: ajax_hit.php.
 */
define('BX_PULL_SKIP_WEBSOCKET', true);

/**
 * Наличие константы включает мобильный режим клиентской конфигурации.
 *
 * Источник: ajax_hit.php.
 */
define('BX_PULL_MOBILE', true);

/**
 * Путь отправки команд в совместимой конфигурации канала. По умолчанию пустая строка.
 *
 * Источник: classes/general/pull_channel.php.
 */
define('BX_PULL_COMMAND_PATH', '');

/**
 * Переопределяет адрес общего push-сервера. Приведён пример хоста.
 *
 * Источник: lib/sharedserver/config.php.
 */
define('PULL_CLOUD_SERVER', 'push.example.com');

/**
 * Переопределяет путь регистрации на общем push-сервере. Приведён пример пути.
 *
 * Источник: lib/sharedserver/config.php.
 */
define('PULL_SHARED_REGISTER_URL', '/register');
