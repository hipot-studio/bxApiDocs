<?php
/**
 * 
 * Класс-контейнер событий модуля <b>ldap</b>
 * 
 * Возврат false прерывает соответствующую операцию. OnBeforeUserLogin получает массив с LOGIN, PASSWORD и LDAP_FILTER по ссылке. OnLdapBeforeSync получает массив с oLdapServer. OnLdapUserFields получает один массив: его элементы 0 и 1 содержат по ссылке поля пользователя сайта и исходную запись LDAP. Источники: classes/general/ldap.php, classes/general/ldap_server.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/ldap/events/index.php
 */
class _CEventsLdap {
/**
 * перед логином пользователя.
 * <i>Вызывается в методе:</i><br>
 * CLDAP::OnUserLogin<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/ldap/events/index.php
 * @author Bitrix
 */
	public static function OnBeforeUserLogin(&$eventParams){}

/**
 * перед синхронизацией с сервером LDAP, позволяет добавлять свою логику синхронизации.
 * <i>Вызывается в методе:</i><br>
 * CLdapServer::Sync<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/ldap/events/index.php
 * @author Bitrix
 */
	public static function OnLdapBeforeSync(&$arParams){}

/**
 * после преобразования атрибутов AD/LDAP в пользовательские свойства, позволяет изменять свойства пользователя, добавлять свою логику определение департамента и начальника.
 * <i>Вызывается в методе:</i><br>
 * CLDAP::GetUserFields<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/ldap/events/index.php
 * @author Bitrix
 */
	public static function OnLdapUserFields($arParams){}
}
