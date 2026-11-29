<?php

/**
 *
 * Класс-контейнер событий модуля <b>socialservices</b>
 *
 */
class _CEventsSocialservices
{
	/**
	 * после добавления пользователя через соцсерсис
	 * <i>Вызывается в методе:</i><br>
	 * CSocServAuthDB::Add<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/socservauthdb.php.
	 * Источник: classes/mysql/authmanager.php.
	 */
	public static function OnAfterSocServUserAdd(&$arFields)
	{
	}

	/**
	 * после обновления данных пользователя
	 * <i>Вызывается в методе:</i><br>
	 * CSocServAuth::Update<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnAfterSocServUserUpdate(&$arFields)
	{
	}

	/**
	 * при построении списка сервисов авторизации
	 * <i>Вызывается в методе:</i><br>
	 * CSocServAuthManager::__construct<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/authmanager.php.
	 */
	public static function OnAuthServicesBuildList()
	{
	}

	/**
	 * перед редиректом на сайт авторизованного через соцсервис пользователя
	 * <i>Вызывается в методе:</i><br>
	 * COpenIDClient::Authorize<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/openidclient.php. Идентификатор модуля при регистрации: main.
	 */
	public static function OnBeforeOpenIDAuthFinalRedirect()
	{
	}

	/**
	 * перед добавлением пользователя через OpenID авторизацию
	 * <i>Вызывается в методе:</i><br>
	 * COpenIDClient::Authorize<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/openidclient.php. Идентификатор модуля при регистрации: main.
	 */
	public static function OnBeforeOpenIDUserAdd()
	{
	}

	/**
	 * перед удалением пользователя
	 * <i>Вызывается в методе:</i><br>
	 * CSocServAuth::Delete<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnBeforeSocServUserDelete($id)
	{
	}

	/**
	 * при публикации сообщения соцсервиса
	 * <i>Вызывается в методе:</i><br>
	 * CSocServAuthManager::PostIntoBuzz<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialservices/events/index.php
	 * @author Bitrix
	 * Источник: classes/general/authmanager.php.
	 */
	public static function OnPublishSocServMessage($arUser, $userTwit, $arSiteId)
	{
	}

	/**
	 * Источник: lib/network.php. Параметры: array($userId, $params['NETWORK_USER_ID'], $params['CLIENT_DOMAIN']).
	 */
	public static function OnAfterRegisterUserByNetwork(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: classes/general/bitrix24net.php.
	 */
	public static function OnBeforeNetworkUserAuthorize(&$arFields, $arB24NetUser, $argument3) {}

	/**
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnBeforeSocServUserAuthorize($argument1, &$socservUserFields, &$errorCode) {}

	/**
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnBeforeSocServUserUpdate($id, &$arFields) {}

	/**
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnFindSocialservicesUser(&$socservUserFields) {}

	/**
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnUserInitialize($USER_ID) {}

	/**
	 * Источник: classes/general/socservauth.php.
	 */
	public static function OnUserLoginSocserv($socservUserFields) {}
}

?>