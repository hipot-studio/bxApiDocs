<?php

/** Код направления экспорта шаблона бизнес-процесса. Источник: classes/general/workflowtemplateloader.php. */
define('BP_EI_DIRECTION_EXPORT', 0);

/** Код направления импорта шаблона бизнес-процесса. Источник: classes/general/workflowtemplateloader.php. */
define('BP_EI_DIRECTION_IMPORT', 1);

/** Исторический пример идентификатора модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', 'bizproc');

/**
 * При истинном значении DocumentService включает мобильный режим отрисовки поля.
 * Источник: classes/general/documentservice.php.
 */
define('BX_MOBILE', true);

/**
 * При наличии флага менеджер сценариев сбрасывает тег кеша привязки меню.
 * Источник: lib/script/manager.php.
 */
define('BX_COMP_MANAGED_CACHE', true);
