<?php

/** Подсказки IDE по глобальным константам модуля disk. */

/**
 * При определении драйвер использует ветки обработки для миграции.
 * Источник: ../lib/driver.php.
 */
define('DISK_MIGRATE_MODE', true);

/**
 * Устанавливается совместимым контроллером при отправке AJAX-ответа, если флаг ещё отсутствует.
 * Источник: ../lib/internals/controller.php.
 */
define('PUBLIC_AJAX_MODE', true);

/**
 * Флаг отключения стандартной инициализации Push and Pull при подготовке конфигурации публичного редактора.
 * Источник: ../lib/document/online/publicpullconfigurator.php.
 */
define('BX_PULL_SKIP_INIT', true);

/**
 * Флаг мобильного контекста, который устанавливает компонент файлового пользовательского поля Диска.
 * Источник: ../install/components/bitrix/disk.uf.file/class.php.
 */
define('BX_MOBILE', true);
