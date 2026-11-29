<?php

/**
 * Подсказки IDE по глобальным константам модуля blog.
 * Значения BLOG_* соответствуют справочнику и закомментированным объявлениям в include.php. BX_MOBILE_LOG упоминается в справочнике; проверки этой константы в локальном модуле blog нет.
 * @link https://dev.1c-bitrix.ru/api_help/blogs/constant.php
 */


/** Запрет доступа. */
define('BLOG_PERMS_DENY', 'D');

/** Чтение доступных объектов блога. */
define('BLOG_PERMS_READ', 'I');

/** Чтение и создание своих записей с премодерацией. */
define('BLOG_PERMS_PREMODERATE', 'K');

/** Чтение и запись своих объектов. */
define('BLOG_PERMS_WRITE', 'P');

/** Чтение, запись своих объектов и модерация. */
define('BLOG_PERMS_MODERATE', 'T');

/** Чтение и изменение всех объектов. */
define('BLOG_PERMS_FULL', 'W');

/** Код объекта прав для записей блога. */
define('BLOG_PERMS_POST', 'P');

/** Код объекта прав для комментариев. */
define('BLOG_PERMS_COMMENT', 'C');

/** Статус черновика. */
define('BLOG_PUBLISH_STATUS_DRAFT', 'D');

/** Статус записи на премодерации. */
define('BLOG_PUBLISH_STATUS_READY', 'K');

/** Статус опубликованной записи. */
define('BLOG_PUBLISH_STATUS_PUBLISH', 'P');

/** Поиск по ID пользователя сайта. */
define('BLOG_BY_USER_ID', 1);

/** Поиск по ID профиля пользователя блога. */
define('BLOG_BY_BLOG_USER_ID', 2);

/** Код действия добавления. */
define('BLOG_ADD', 1);

/** Код действия изменения. */
define('BLOG_CHANGE', 2);

/** Код действия сброса. */
define('BLOG_RESET', 3);

// ADMIN_MODULE_NAME
define('ADMIN_MODULE_NAME', 'blog');

// ADMIN_MODULE_ICON
define('ADMIN_MODULE_ICON', '<a href="/bitrix/admin/blog.php?lang='.LANG.'"><img src="/bitrix/images/blog/blog.gif" width="48" height="48" border="0" alt="'.GetMessage('BLOG_ICON_TITLE').'" title="'.GetMessage('BLOG_ICON_TITLE').'"></a>');

/**
 * Кодировка контекста, которую читает построитель RSS. Значение приведено как пример.
 *
 * Источник: general/blog.php.
 */
define('SITE_CHARSET', 'UTF-8');

/**
 * Имя сервера текущего сайта для построения URL в RSS. Значение задаёт пролог.
 *
 * Источник: general/blog.php.
 */
define('SITE_SERVER_NAME', '');
