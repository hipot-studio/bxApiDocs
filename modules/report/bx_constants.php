<?php
/** Флаг публичного AJAX. Совместимый контроллер отчётов задаёт true при подготовке ответа, если флаг ещё отсутствует. Источник: lib/internals/controller.php. */
define('PUBLIC_AJAX_MODE', true);

/** Исторический пример идентификатора модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', 'report');

/**
 * При наличии флага отчёты используют увеличенный TTL для кеша прав и совместного доступа.
 * Источник: lib/rightsmanager.php, lib/sharing.php.
 */
define('BX_COMP_MANAGED_CACHE', true);
