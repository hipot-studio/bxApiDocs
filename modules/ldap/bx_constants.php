<?php
/** Исторический пример идентификатора модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_NAME', "ldap");

/** Исторический пример разметки значка модуля. Объявление в prolog.php закомментировано. */
define('ADMIN_MODULE_ICON', "<img src=\"/bitrix/images/ldap/ldap.gif\" width=\"48\" height=\"48\" border=\"0\" alt=\""."LDAP"."\" title=\""."LDAP"."\">");

/**
 * Если константа определена, LDAP-привязка пропускает перенаправление на порт авторизации.
 * Источник: classes/general/ldap_util.php.
 */
define('LDAP_NO_PORT_REDIRECTION', true);
