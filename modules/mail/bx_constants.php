<?php
/**
 * B_MAIL_TIMEOUT
 * Таймаут соединения в секундах при отсутствии настройки connect_timeout. Источник: lib/imap.php и lib/smtp.php.
 */
define('B_MAIL_TIMEOUT', 30);

/**
 * B_MAIL_CHECK_SPAM
 */
define('B_MAIL_CHECK_SPAM', "Y");

/**
 * B_MAIL_SPAM_COEFF
 */
define('B_MAIL_SPAM_COEFF', 80);

/**
 * B_MAIL_SAVE_SRC
 */
define('B_MAIL_SAVE_SRC', "N");

/**
 * B_MAIL_SAVE_ATTACHMENTS
 */
define('B_MAIL_SAVE_ATTACHMENTS', "Y");

/**
 * B_MAIL_KEEP_LOG
 * Срок хранения журнала в днях, если параметр time_keep_log не задан. Источник: classes/mysql/mail.php.
 */
define('B_MAIL_KEEP_LOG', "7");

/**
 * B_MAIL_WORD_CNT
 */
define('B_MAIL_WORD_CNT', 21);

/**
 * B_MAIL_MIN_CNT
 */
define('B_MAIL_MIN_CNT', 5);

/**
 * ADMIN_MODULE_NAME
 */
define('ADMIN_MODULE_NAME', "mail");

/**
 * NOT_CHECK_PERMISSIONS
 */
define('NOT_CHECK_PERMISSIONS', true);

/**
 * BX_BUFFER_USED
 */
define('BX_BUFFER_USED', false);

/**
 * BX_NO_ACCELERATOR_RESET
 */
define('BX_NO_ACCELERATOR_RESET', true);


?>