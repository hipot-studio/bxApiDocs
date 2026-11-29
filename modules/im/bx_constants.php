<?php

/** Значения IM_REVISION и IM_REVISION_MOBILE сверены с include.php. Имена IM_MOBILE_REVISION и IM_MOBILE_CACHE_VERSION сохранены как исторические: в локальном модуле их определения и чтение не найдены. */

/**
 * IM_REVISION
 */
define('IM_REVISION', 117);

/**
 * IM_MOBILE_REVISION
 */
define('IM_MOBILE_REVISION', 6);

/**
 * IM_MOBILE_CACHE_VERSION
 */
define('IM_MOBILE_CACHE_VERSION', 1);

/**
 * IM_MESSAGE_SYSTEM
 */
define('IM_MESSAGE_SYSTEM', "S");

/**
 * IM_MESSAGE_PRIVATE
 */
define('IM_MESSAGE_PRIVATE', "P");

/**
 * IM_MESSAGE_CHAT
 */
define('IM_MESSAGE_CHAT', "C");

/**
 * IM_MESSAGE_OPEN
 */
define('IM_MESSAGE_OPEN', "O");

/**
 * IM_NOTIFY_CONFIRM
 */
define('IM_NOTIFY_CONFIRM', 1);

/**
 * IM_NOTIFY_FROM
 */
define('IM_NOTIFY_FROM', 2);

/**
 * IM_NOTIFY_SYSTEM
 */
define('IM_NOTIFY_SYSTEM', 4);

/**
 * IM_STATUS_UNREAD
 */
define('IM_STATUS_UNREAD', 0);

/**
 * IM_STATUS_NOTIFY
 */
define('IM_STATUS_NOTIFY', 1);

/**
 * IM_STATUS_READ
 */
define('IM_STATUS_READ', 2);

/**
 * IM_CALL_NONE
 */
define('IM_CALL_NONE', 0);

/**
 * IM_CALL_VIDEO
 */
define('IM_CALL_VIDEO', 1);

/**
 * IM_CALL_AUDIO
 */
define('IM_CALL_AUDIO', 2);

/**
 * IM_MAIL_SKIP
 */
define('IM_MAIL_SKIP', '#SKIP#');

/**
 * IM_CALL_STATUS_NONE
 */
define('IM_CALL_STATUS_NONE', 0);

/**
 * IM_CALL_STATUS_WAIT
 */
define('IM_CALL_STATUS_WAIT', 1);

/**
 * IM_CALL_STATUS_ANSWER
 */
define('IM_CALL_STATUS_ANSWER', 2);

/**
 * IM_CALL_STATUS_DECLINE
 */
define('IM_CALL_STATUS_DECLINE', 3);

/**
 * IM_CALL_END_BUSY
 */
define('IM_CALL_END_BUSY', 'busy');

/**
 * IM_CALL_END_DECLINE
 */
define('IM_CALL_END_DECLINE', 'decline');

/**
 * IM_CALL_END_TIMEOUT
 */
define('IM_CALL_END_TIMEOUT', 'waitTimeout');

/**
 * IM_CALL_END_ACCESS
 */
define('IM_CALL_END_ACCESS', 'errorAccess');

/**
 * IM_CALL_END_OFFLINE
 */
define('IM_CALL_END_OFFLINE', 'errorOffline');

/**
 * IM_SPEED_NOTIFY
 */
define('IM_SPEED_NOTIFY', 1);

/**
 * IM_SPEED_MESSAGE
 */
define('IM_SPEED_MESSAGE', 2);

/**
 * IM_SPEED_GROUP
 */
define('IM_SPEED_GROUP', 3);

/**
 * IM_NOTIFY_FEATURE_SITE
 */
define('IM_NOTIFY_FEATURE_SITE', "site");

/**
 * IM_NOTIFY_FEATURE_XMPP
 */
define('IM_NOTIFY_FEATURE_XMPP', "xmpp");

/**
 * IM_NOTIFY_FEATURE_MAIL
 */
define('IM_NOTIFY_FEATURE_MAIL', "mail");

/**
 * IM_NOTIFY_FEATURE_PUSH
 */
define('IM_NOTIFY_FEATURE_PUSH', "push");

/**
 * IM_MESSAGE_GROUP
 */
define('IM_MESSAGE_GROUP', "C");

/**
 * Ревизия мобильного API, синхронизированная с компонентами im.recent и im.dialog.
 * Источник: include.php.
 */
define('IM_REVISION_MOBILE', 8);

/**
 * Код сообщения в треде.
 * Источник: include.php.
 */
define('IM_MESSAGE_THREAD', "T");

/**
 * Код сообщения открытой линии.
 * Источник: include.php.
 */
define('IM_MESSAGE_OPEN_LINE', "L");

/**
 * Код типа личного чата.
 * Источник: include.php.
 */
define('IM_CHAT_TYPE_PERSONAL', "PERSONAL");

/**
 * Код уведомления, соответствующий сообщению.
 * Источник: include.php.
 */
define('IM_NOTIFY_MESSAGE', 0);

/**
 * Код статуса доставки сообщения.
 * Источник: include.php.
 */
define('IM_MESSAGE_STATUS_RECEIVED', 'received');

/**
 * Код статуса доставки сообщения.
 * Источник: include.php.
 */
define('IM_MESSAGE_STATUS_ERROR', 'error');

/**
 * Код статуса доставки сообщения.
 * Источник: include.php.
 */
define('IM_MESSAGE_STATUS_DELIVERED', 'delivered');

/**
 * Код проверки обновления записи.
 * Источник: include.php.
 */
define('IM_CHECK_UPDATE', 'update');

/**
 * Код проверки удаления записи.
 * Источник: include.php.
 */
define('IM_CHECK_DELETE', 'delete');

/**
 * Код платформы настольного клиента.
 * Источник: include.php.
 */
define('IM_DESKTOP_WINDOWS', 'windows');

/**
 * Код платформы настольного клиента.
 * Источник: include.php.
 */
define('IM_DESKTOP_MAC', 'mac');

/**
 * Код платформы настольного клиента.
 * Источник: include.php.
 */
define('IM_DESKTOP_LINUX', 'linux');
