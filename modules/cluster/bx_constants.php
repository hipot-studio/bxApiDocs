<?php

/**
 * BX_MEMCACHE_CLUSTER.
 * Пример строкового идентификатора кластера для ключей кеша Memcache.
 * Источник: classes/general/memcache_cache.php.
 */
define('BX_MEMCACHE_CLUSTER', EscapePHPString(CMain::GetServerUniqID()));

// CACHED_b_cluster_dbnode
/**
 * Пример TTL кеша узлов в секундах. Источник: include.php.
 */
define('CACHED_b_cluster_dbnode', 3_600);

// ADMIN_MODULE_NAME
define('ADMIN_MODULE_NAME', 'cluster');

/**
 * Пример идентификатора группы кластера. При определении используется для выбора узлов.
 * Источник: include.php.
 */
define('BX_CLUSTER_GROUP', 1);
