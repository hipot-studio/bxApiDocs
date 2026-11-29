<?php

/** TTL управляемого кеша настроек хранилищ. false отключает кеш. Значение 360000 приведено в закомментированном объявлении в include.php. */
define('CACHED_b_clouds_file_bucket', 360_000);

/** TTL кеша результатов изменения размера облачных изображений. Значение 360000 приведено в закомментированном объявлении в include.php. */
define('CACHED_clouds_file_resize', 360_000);

/**
 * При строгом равенстве true включает совместимый способ кодирования частей URL с преобразованием кодировки.
 * Источник: classes/general/util.php.
 */
define('BX_CLOUD_OLD_URL_ENCODE', true);

/**
 * Наличие включает диагностику операций обновления счётчиков облачного хранилища.
 * Источник: classes/general/storage_bucket.php.
 */
define('BX_CLOUDS_COUNTERS_DEBUG', true);

/**
 * Наличие включает дополнительную диагностику ошибок запросов к облачному хранилищу.
 * Источник: classes/general/storage_service.php.
 */
define('BX_CLOUDS_ERROR_DEBUG', true);

/**
 * Наличие включает трассировку запросов в службе STS для методов, отличных от GET и HEAD.
 * Источник: classes/general/security_service_sts.php.
 */
define('BX_CLOUDS_TRACE', true);

/**
 * Служебный признак удаления модуля. При наличии пропускается выполнение кешированных обработчиков в CCloudStorage.
 * Источник: classes/general/storage.php.
 */
define('BX_CLOUDS_UNINSTALLED', true);
