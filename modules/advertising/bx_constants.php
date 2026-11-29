<?php

/** Коэффициент допуска отклонения при проверке равномерности показов. Источник: classes/general/advertising.php. */
define('BANNER_UNIFORMITY_DIVERGENCE_COEF', 0.05);

/** Исторический пример идентификатора модуля. Объявление в локальном prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', 'advertising');

/**
 * При наличии флага модуль использует управляемый кеш компонента и сбрасывает кеш при изменении баннеров.
 * Источник: classes/general/advertising.php, install/components/bitrix/advertising.banner/class.php.
 */
define('BX_COMP_MANAGED_CACHE', true);

/**
 * Формат даты из пролога. При задании конечной даты без времени модуль использует длину формата для подстановки 23:59:59. Приведён пример.
 * Источник: classes/general/advertising.php.
 */
define('FORMAT_DATE', 'DD.MM.YYYY');
