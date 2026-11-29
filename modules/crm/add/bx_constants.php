<?php

/** Подсказки IDE по глобальным константам модуля crm. */

/**
 * Идентификатор модуля календаря для интеграции CRM.
 * Источник: ../include.php.
 */
define('CRM_MODULE_CALENDAR_ID', 'calendar');

/**
 * Уровень прав CRM. Доступ отсутствует.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_NONE', '');

/**
 * Уровень прав CRM. Свои записи.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_SELF', 'A');

/**
 * Уровень прав CRM. Записи подразделения.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_DEPARTMENT', 'D');

/**
 * Уровень прав CRM. Записи подразделения и подчинённых подразделений.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_SUBDEPARTMENT', 'F');

/**
 * Уровень прав CRM. Открытые записи.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_OPEN', 'O');

/**
 * Уровень прав CRM. Все записи.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_ALL', 'X');

/**
 * Уровень прав CRM. Настройка прав.
 * Источник: ../include.php.
 */
define('BX_CRM_PERM_CONFIG', 'C');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_LEAD_ENTITY', 'CRMLEAD');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_CONTACT_ENTITY', 'CRMCONTACT');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_COMPANY_ENTITY', 'CRMCOMPANY');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_DEAL_ENTITY', 'CRMDEAL');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_ACTIVITY_ENTITY', 'CRMACTIVITY');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_INVOICE_ENTITY', 'CRMINVOICE');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_ORDER_ENTITY', 'CRMORDER');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_SUSPENDED_LEAD_ENTITY', 'CRMSULEAD');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_SUSPENDED_CRM_CONTACT_ENTITY', 'CRMSUCONTACT');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_SUSPENDED_CRM_COMPANY_ENTITY', 'CRMSUCOMPANY');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_SUSPENDED_DEAL_ENTITY', 'CRMSUDEAL');

/**
 * Код типа сущности CRM для интеграции с социальной сетью.
 * Источник: ../include.php.
 */
define('SONET_CRM_SUSPENDED_ACTIVITY_ENTITY', 'CRMSUACTIVITY');

/**
 * Код представления CRM (undefined).
 * Источник: ../include.php.
 */
define('BX_CRM_VIEW_UNDEFINED', 0);

/**
 * Код представления CRM (list).
 * Источник: ../include.php.
 */
define('BX_CRM_VIEW_LIST', 1);

/**
 * Код представления CRM (widget).
 * Источник: ../include.php.
 */
define('BX_CRM_VIEW_WIDGET', 2);

/**
 * Код представления CRM (kanban).
 * Источник: ../include.php.
 */
define('BX_CRM_VIEW_KANBAN', 3);

/**
 * Код представления CRM (calendar).
 * Источник: ../include.php.
 */
define('BX_CRM_VIEW_CALENDAR', 4);

/**
 * Тип реестра для совместимости с API заказов.
 * Источник: ../include.php.
 */
define('REGISTRY_TYPE_CRM_INVOICE', 'CRM_INVOICE');

/**
 * Тип реестра для совместимости с API заказов.
 * Источник: ../include.php.
 */
define('REGISTRY_TYPE_CRM_QUOTE', 'CRM_QUOTE');

/**
 * Идентификатор сущности CRM для интеграции.
 * Источник: ../include.php.
 */
define('ENTITY_CRM_COMPANY', 'ENTITY_CRM_COMPANY');

/**
 * Идентификатор сущности CRM для интеграции.
 * Источник: ../include.php.
 */
define('ENTITY_CRM_CONTACT', 'ENTITY_CRM_CONTACT');

/**
 * Идентификатор сущности CRM для интеграции.
 * Источник: ../include.php.
 */
define('ENTITY_CRM_CONTACT_COMPANY_COLLECTION', 'ENTITY_CRM_CONTACT_COMPANY_COLLECTION');

/**
 * Идентификатор сущности CRM для интеграции.
 * Источник: ../include.php.
 */
define('ENTITY_CRM_ORDER_DEAL_BINDING', 'ENTITY_CRM_ORDER_DEAL_BINDING');

/**
 * TTL кеша справочников статусов CRM в секундах.
 * Источник: ../classes/general/crm_status.php.
 */
define('CACHED_b_crm_status', 360_000);

/**
 * TTL управляемого кеша множественных полей в секундах.
 * Источник: ../classes/general/crm_field_multi.php.
 */
define('CACHED_b_field_multi', 360_000);

/**
 * Истинное значение включает журналирование ошибок импорта внешнего магазина.
 * Источник: ../classes/general/crm_external_sale_import.php.
 */
define('CRM_ERROR_LOG', true);
