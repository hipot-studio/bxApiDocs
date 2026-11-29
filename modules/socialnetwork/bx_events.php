<?php

/**
 *
 * Класс-контейнер событий модуля <b>socialnetwork</b>
 *
 * OnParseSocNetComponentPath встречается в регистрациях обработчиков соседних модулей.
 * Точка отправки в локальной копии socialnetwork не найдена.
 * OnBeforeSocServUserAuthorize регистрируется для модуля socialservices.
 *
 * @link https://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
 */
class _CEventsSocialnetwork
{
	/**
	 * <p>Вызывается перед удалением связи между пользователем и рабочей группой.</p>
	 *
	 *
	 * @param mixed $intID ID записи.
	 *
	 * @return bool <p>Обработчик должен вернуть false в случае если необходимо отменить
	 * удаление связи.</p><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetUserToGroupDelete.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetUserToGroupDelete($id)
	{
	}

	/**
	 * <p>Вызывается в момент удаления связи между пользователем и рабочей группой.</p>
	 *
	 *
	 * @param mixed $intID ID связи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetUserToGroupDelete.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserToGroupDelete($id, $relationFields)
	{
	}

	/**
	 * Событие вызывается в методе создания новой рабочей группы до вставки, и может быть использовано для отмены вставки или переопределения некоторых полей.
	 *
	 *
	 * @param array &$arParams Массив полей новой рабочей группы.
	 *
	 * @return bool <p>Для отмены добавления и прекращении выполнения метода создания
	 * рабочей группы необходимо в функции-обработчике вернуть <i>false</i>.
	 * </p><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetGroupAdd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetGroupAdd(&$arFields)
	{
	}

	/**
	 * Событие вызывается после добавления новой рабочей группы.
	 *
	 *
	 * @param int    $ID ID добавленной группы.
	 *
	 * @param array &$arFields Поля группы, по ссылке.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetGroupAdd.php
	 * @author Bitrix
	 */
	public static function OnSocNetGroupAdd($ID, &$arFields)
	{
	}

	/**
	 * Событие вызывается в методе изменения параметров рабочей группы до изменения, и может быть использовано для отмены изменения или переопределения
	 * некоторых полей.
	 *
	 *
	 * @param int    $ID Идентификатор группы
	 *
	 * @param array &$arParams Массив полей изменяемой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetGroupUpdate.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetGroupUpdate($ID, &$arFields)
	{
	}

	/**
	 * Событие вызывается после изменения рабочей группы.
	 *
	 *
	 * @param int $IDarray Идентификатор группы
	 *
	 * @param     $ID &$arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetGroupUpdate.php
	 * @author Bitrix
	 */
	public static function OnSocNetGroupUpdate($ID, &$arFields, $changedFieldNames)
	{
	}

	/**
	 * Событие вызывается при инициализации модуля социальной сети после заполнения массива дополнительного функционала. Оно может быть использовано для
	 * изменения массива дополнительного функционала.
	 *
	 *
	 * @param array &$arSocNetFeaturesSettings Массив с описанием дополнительного функционала.
	 *
	 * @return bool
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnFillSocNetFeaturesList.php
	 * @author Bitrix
	 */
	public static function OnFillSocNetFeaturesList(&$arSocNetFeaturesSettings, $siteId = null)
	{
	}

	/**
	 * <p>Вызывается перед удалением рабочей группы.</p>
	 *
	 *
	 * @param mixed $intID ID рабочей группы.
	 *
	 * @return bool <p>Обработчик должен вернуть false в случае если необходимо отменить
	 * удаление рабочей группы.</p><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetGroupDelete.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetGroupDelete($ID)
	{
	}

	/**
	 * <p>Вызывается в момент удаления рабочей группы.</p>
	 *
	 *
	 * @param mixed $intID ID рабочей группы.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetGroupDelete.php
	 * @author Bitrix
	 */
	public static function OnSocNetGroupDelete($ID)
	{
	}

	/**
	 * <p>Вызывается перед удалением дополнительного функционала.</p>
	 *
	 *
	 * @param mixed $intID ID записи.
	 *
	 * @return bool <br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetFeatures.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetFeatures($ID)
	{
	}

	/**
	 * <p>Вызывается в момент удаления дополнительного функционала.</p>
	 *
	 *
	 * @param mixed $intID ID записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetFeatures.php
	 * @author Bitrix
	 */
	public static function OnSocNetFeatures($ID)
	{
	}

	/**
	 * Событие вызывается в методе изменения параметров дополнительного функционала до изменения, и может быть использовано для отмены изменения или
	 * переопределения некоторых полей.
	 *
	 *
	 * @param int $IDarray идентификатор группы
	 *
	 * @param     $ID &$arParams  Массив полей изменяемой записи.
	 *
	 * @return bool <i>false</i><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetFeaturesUpdate.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetFeaturesUpdate($ID, &$arFields)
	{
	}

	/**
	 * Событие вызывается после изменения записи дополнительного функционала.
	 *
	 *
	 * @param int $IDarray Идентификатор группы
	 *
	 * @param     $ID &$arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetFeaturesUpdate.php
	 * @author Bitrix
	 */
	public static function OnSocNetFeaturesUpdate($ID, $arFields)
	{
	}

	/**
	 * <p>Вызывается перед удалением прав на дополнительный функционал.</p>
	 *
	 *
	 * @param mixed $intID ID записи.
	 *
	 * @return bool <br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetFeaturesPermsDelete.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetFeaturesPermsDelete($ID)
	{
	}

	/**
	 * <p>Вызывается в момент удаления права на дополнительный функционал.</p>
	 *
	 *
	 * @param mixed $intID ID записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetFeaturesPermsDelete.php
	 * @author Bitrix
	 */
	public static function OnSocNetFeaturesPermsDelete($ID)
	{
	}

	/**
	 * Событие вызывается в методе изменения параметров права на доступ к дополнительному функционалу до изменения, и может быть использовано для отмены
	 * изменения или переопределения некоторых полей.
	 *
	 *
	 * @param int $IDarray идентификатор группы
	 *
	 * @param     $ID &$arParams  Массив полей изменяемой записи.
	 *
	 * @return bool <i>false</i><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetFeaturesPermsUpdate.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetFeaturesPermsUpdate($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается после изменения права на дополнительный функционал.
	 *
	 *
	 * @param int $IDarray идентификатор группы
	 *
	 * @param     $ID &$arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetFeaturesPermsUpdate.php
	 * @author Bitrix
	 */
	public static function OnSocNetFeaturesPermsUpdate($ID, $arFields)
	{
	}

	/**
	 * <p>Вызывается перед удалением сообщения.</p>
	 *
	 *
	 * @param mixed $intID ID сообщения.
	 *
	 * @return bool <p>Обработчик должен вернуть false в случае если необходимо отменить
	 * удаление сообщения.</p><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetMessagesDelete.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetMessagesDelete($ID)
	{
	}

	/**
	 * <p>Вызывается в момент удаления сообщения.</p>
	 *
	 *
	 * @param mixed $intID ID сообщения.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetMessagesDelete.php
	 * @author Bitrix
	 */
	public static function OnSocNetMessagesDelete($ID)
	{
	}

	/**
	 * Событие вызывается в методе создания новой записи дополнительного функционала до вставки, и может быть использовано для отмены вставки или
	 * переопределения некоторых полей.
	 *
	 *
	 * @param array &$arParams Массив полей новой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetFeaturesAdd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetFeaturesAdd($arFields)
	{
	}

	/**
	 * Событие вызывается после добавления нового дополнительного функционала.
	 *
	 *
	 * @param array &$arFields Массив полей новой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetFeaturesAdd.php
	 * @author Bitrix
	 */
	public static function OnSocNetFeaturesAdd($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается в методе создания записи права на дополнительный функционал до вставки, и может быть использовано для отмены вставки или
	 * переопределения некоторых полей.
	 *
	 *
	 * @param array &$arParams Массив полей новой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetFeaturesPermsAdd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetFeaturesPermsAdd($arFields)
	{
	}

	/**
	 * Событие вызывается после добавления новой записи права на дополнительный функционал.
	 *
	 *
	 * @param array &$arFields Массив полей новой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetFeaturesPermsAdd.php
	 * @author Bitrix
	 */
	public static function OnSocNetFeaturesPermsAdd($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается в методе создания сообщения до вставки, и может быть использовано для отмены вставки или переопределения некоторых полей.
	 *
	 *
	 * @param array &$arParams Массив полей новой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetMessagesAdd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetMessagesAdd(&$arFields)
	{
	}

	/**
	 * Событие вызывается после добавления нового сообщения.
	 *
	 *
	 * @param mixed  $intID Массив полей новой записи.
	 *
	 * @param array &$arFields
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetMessagesAdd.php
	 * @author Bitrix
	 */
	public static function OnSocNetMessagesAdd($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается в методе изменения параметров сообщения до изменения, и может быть использовано для отмены изменения или переопределения некоторых
	 * полей.
	 *
	 *
	 * @param int $IDarray идентификатор группы
	 *
	 * @param     $ID &$arParams  Массив полей изменяемой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetMessagesUpdate.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetMessagesUpdate($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается после изменения сообщения.
	 *
	 *
	 * @param int $IDarray Идентификатор группы
	 *
	 * @param     $ID &$arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetMessagesUpdate.php
	 * @author Bitrix
	 */
	public static function OnSocNetMessagesUpdate($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается в методе создания связи между пользователем и рабочей группой до вставки, и может быть использовано для отмены вставки или
	 * переопределения некоторых полей.
	 *
	 *
	 * @param array &$arParams Массив полей новой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetUserToGroupAdd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetUserToGroupAdd(&$arFields)
	{
	}

	/**
	 * Событие вызывается после добавления новой связи между пользователем и рабочей группой.
	 *
	 *
	 * @param array &$arFields Массив полей новой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetUserToGroupAdd.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserToGroupAdd($ID, &$arFields)
	{
	}

	/**
	 * Событие вызывается в методе изменения параметров связи между пользователем и рабочей группой до изменения, и может быть использовано для отмены
	 * изменения или переопределения некоторых полей.
	 *
	 *
	 * @param int $IDarray идентификатор группы
	 *
	 * @param     $ID &$arParams  Массив полей изменяемой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetUserToGroupUpdate.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetUserToGroupUpdate($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается после изменения связи между пользователем и рабочей группой.
	 *
	 *
	 * @param int $IDarray Идентификатор группы
	 *
	 * @param     $ID &$arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetUserToGroupUpdate.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserToGroupUpdate($ID, $arFields, $arUser2GroupOld)
	{
	}

	/**
	 * Событие вызывается в методе создания связи между пользователями до вставки, и может быть использовано для отмены вставки или переопределения некоторых
	 * полей.
	 *
	 *
	 * @param array &$arParams Массив полей новой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetUserRelationsAdd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetUserRelationsAdd(&$arFields)
	{
	}

	/**
	 * Событие вызывается после добавления новой связи между пользователями.
	 *
	 *
	 * @param array &$arFields Массив полей новой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetUserRelationsAdd.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserRelationsAdd($ID, &$arFields)
	{
	}

	/**
	 * Событие вызывается в методе изменения параметров связи между пользователями до изменения, и может быть использовано для отмены изменения или
	 * переопределения некоторых полей.
	 *
	 *
	 * @param int $IDarray идентификатор группы
	 *
	 * @param     $ID &$arParams  Массив полей изменяемой записи.
	 *
	 * @return bool <i>false</i><br><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetUserRelationsUpdate.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetUserRelationsUpdate($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается после изменения связи между пользователями.
	 *
	 *
	 * @param int $IDarray Идентификатор группы
	 *
	 * @param     $ID &$arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetUserRelationsUpdate.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserRelationsUpdate($ID, $arFields)
	{
	}

	/**
	 * <p>Вызывается в момент удаления связи между пользователями.</p>
	 *
	 *
	 * @param mixed $intID ID связи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnSocNetUserRelationsDelete.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserRelationsDelete($ID)
	{
	}

	/**
	 * <p>Вызывается перед удалением связи между пользователями.</p>
	 *
	 *
	 * @param mixed $intID ID связи.
	 *
	 * @return bool <p>Обработчик должен вернуть false в случае если необходимо отменить
	 * удаление связи.</p><br><br>
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/OnBeforeSocNetUserRelationsDelete.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetUserRelationsDelete($ID)
	{
	}

	/**
	 * при включенной поддержке ЧПУ компонента социальной сети в самом начале работы компонента. Позволяет подключить свои пути для ЧПУ в комплексном
	 * компоненте соцсети.
	 * <pre class="syntax">OnParseSocNetComponentPathHandler (&amp;$arDefaultUrlTemplates404, &amp;$arCustomPagesPath, $arParams) {
	 * } </pre>
	 *
	 * <i>Вызывается в методе:</i><br>
	 *  <br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnParseSocNetComponentPath(&$arDefaultUrlTemplates404, &$arCustomPagesPath, $arParams)
	{
	}

	/**
	 * добавляет тип сущности Живой ленты.
	 * <i>Вызывается в методе:</i><br>
	 * CSocNetAllowed::RunEventForAllowedEntityType<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnFillSocNetAllowedSubscribeEntityTypes(&$newAllowedEntityTypes)
	{
	}

	/**
	 * при добавлении прав на запись Живой ленты.
	 * <i>Вызывается в методе:</i><br>
	 * CSocNetLogRights::Add<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetLogRightsAdd($LOG_ID, $GROUP_CODE)
	{
	}

	/**
	 * при изменении прав на запись Живой ленты.
	 * <i>Вызывается в методе:</i><br>
	 * CSocNetLogRights::Update<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetLogRightsUpdate($RIGHT_ID, &$GROUP_CODE)
	{
	}

	/**
	 * при отправке запроса на вступление в группу соцсети
	 * <i>Вызывается в методе:</i><br>
	 * CSocNetUserToGroup::SendRequestToJoinGroup<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnSocNetSendRequestToJoinGroup($relationId, $relationFields)
	{
	}

	/**
	 * при получении подтверждения запроса о членстве в группе соцсети
	 * <i>Вызывается в методе:</i><br>
	 * CSocNetUserToGroup::UserConfirmRequestToBeMember<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserConfirmRequestToBeMember($relationId, $arResult)
	{
	}

	/**
	 * при получении отклонении запроса о членстве в группе соцсети
	 * <i>Вызывается в методе:</i><br>
	 * CSocNetUserToGroup::UserRejectRequestToBeMember<br><br>
	 *
	 *
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/index.php
	 * @author Bitrix
	 */
	public static function OnSocNetUserRejectRequestToBeMember($relationId, $arResult)
	{
	}

	/**
	 * Событие вызывается перед добавлением комментария в Живую ленту..
	 *
	 *
	 * @param int $IDarray Идентификатор добавленного комментария.
	 *
	 * @param     $ID &$arFields  Массив полей добавляемого комментария.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/onbeforesocnetlogcommentadd.php
	 * @author Bitrix
	 */
	public static function OnBeforeSocNetLogCommentAdd(&$arFields)
	{
	}

	/**
	 * Событие вызывается после добавления комментария в Живую ленту.
	 *
	 *
	 * @param array $arFields Массив полей добавляемого комментария.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/onaftersocnetlogcommentadd.php
	 * @author Bitrix
	 */
	public static function OnAfterSocNetLogCommentAdd($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается после изменения записи Живой ленты.
	 *
	 *
	 * @param int $IDarray Идентификатор записи.
	 *
	 * @param     $ID $arFields  Массив полей изменяемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/onaftersocnetlogupdate.php
	 * @author Bitrix
	 */
	public static function OnAfterSocNetLogUpdate($ID, $arFields)
	{
	}

	/**
	 * Событие вызывается после добавлении записи Живой ленты.
	 *
	 *
	 * @param array $arFields Массив полей добавляемой записи.
	 *
	 * @return mixed
	 *
	 * @static
	 * @link http://dev.1c-bitrix.ru/api_help/socialnetwork/events/onaftersocnetlogadd.php
	 * @author Bitrix
	 */
	public static function OnAfterSocNetLogAdd($arFields)
	{
	}
	
	/**
	 * @param \CSocServAuth      $service
	 * @param array $fields
	 * @param string  $errorCode
	 *
	 * @return bool
	 * @see \CSocServAuth::AuthorizeUser
	 */
	public static function OnBeforeSocServUserAuthorize(\CSocServAuth $service, array &$fields, &$errorCode): bool
	{
		return true;
	}

	/**
	 * После добавления комментария к записи ленты.
	 * Источник: lib/componenthelper.php.
	 */
	public static function OnAfterSonetLogEntryAddComment($comment)
	{
	}

	/**
	 * При выборе адреса перенаправления из профиля. Параметры userFields.
	 * Источник: lib/componenthelper.php.
	 */
	public static function onUserProfileRedirectGetUrl(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе описаний событий ленты.
	 * Источник: classes/general/functions.php.
	 */
	public static function OnFillSocNetLogEvents(&$newAllowedLogEvent)
	{
	}

	/**
	 * При удалении тематики рабочих групп.
	 * Источник: classes/general/group_subject.php.
	 */
	public static function OnSocNetGroupSubjectDelete($ID)
	{
	}

	/**
	 * При изменении тематики рабочих групп.
	 * Источник: classes/general/group_subject.php.
	 */
	public static function OnSocNetGroupSubjectUpdate($ID, &$arFields)
	{
	}

	/**
	 * При удалении комментария ленты.
	 * Источник: classes/general/log_comments.php.
	 */
	public static function OnSocNetLogCommentDelete($ID)
	{
	}

	/**
	 * При получении полей объекта для уведомления об упоминании.
	 * Источник: classes/general/log_comments.php.
	 */
	public static function OnSendMentionGetEntityFields($arCommentFields)
	{
	}

	/**
	 * При поиске получателей записи.
	 * Источник: classes/general/log_destination.php.
	 */
	public static function OnSocNetLogDestinationSearchUsers($arSearchValue, &$filter, &$select)
	{
	}

	/**
	 * При подготовке данных получателя записи.
	 * Источник: classes/general/log_destination.php.
	 */
	public static function OnSocNetLogDestinationFormatUser($arUser, &$arRes)
	{
	}

	/**
	 * После изменения режима подписки на запись.
	 * Источник: classes/general/log_follow.php.
	 */
	public static function onAfterLogFollowSet($log_id, $type, $user_id)
	{
	}

	/**
	 * В начале обработки добавленного комментария форума.
	 * Источник: classes/general/log_forum_comments.php.
	 */
	public static function onAfterCommentAddBefore($entityType, $entityId, $arData)
	{
	}

	/**
	 * После обработки добавленного комментария форума.
	 * Источник: classes/general/log_forum_comments.php.
	 */
	public static function onAfterCommentAddAfter($entityType, $entityId, $arData, $log_id)
	{
	}

	/**
	 * После обработки изменения комментария форума.
	 * Источник: classes/general/log_forum_comments.php.
	 */
	public static function onAfterCommentUpdateAfter($entityType, $entityId, $arData, $log_id)
	{
	}

	/**
	 * При удалении прав ленты.
	 * Источник: classes/general/log_rights.php.
	 */
	public static function OnSocNetLogRightsDelete($LOG_ID)
	{
	}

	/**
	 * После форматирования получателей ленты.
	 * Источник: classes/general/log_tools.php.
	 */
	public static function OnAfterSocNetLogFormatDestination(&$arDestination)
	{
	}

	/**
	 * При отображении источника записи ленты.
	 * Источник: classes/general/log_tools.php.
	 */
	public static function OnShowSocNetSourceType($source_type, $bMobile)
	{
	}

	/**
	 * При подготовке записи к поисковой индексации.
	 * Источник: classes/general/search.php.
	 */
	public static function BeforeIndexSocNet($search, $arFields)
	{
	}

	/**
	 * После удаления участника группы.
	 * Источник: classes/general/user_group.php.
	 */
	public static function OnAfterSocNetUserToGroupDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При добавлении тематики рабочих групп.
	 * Источник: classes/mysql/group_subject.php.
	 */
	public static function OnSocNetGroupSubjectAdd($ID, &$arFields)
	{
	}

	/**
	 * Перед добавлением записи ленты.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnBeforeSocNetLogAdd(&$arFields)
	{
	}

	/**
	 * Перед обновлением записи ленты.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnBeforeSocNetLogUpdate(&$arFields)
	{
	}

	/**
	 * При дополнении полей записи ленты.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnFillSocNetLogFields(&$arFields)
	{
	}

	/**
	 * При сборе SQL выборки ленты.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnBuildSocNetLogSql(&$arFields, &$arOrder, &$arFilter, &$arGroupBy, &$arSelectFields, &$arSqls)
	{
	}

	/**
	 * При сборе условий доступа к ленте.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnBuildSocNetLogPerms(&$altPerms, $permParams)
	{
	}

	/**
	 * Перед удалением записи ленты.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnBeforeSocNetLogDelete($ID)
	{
	}

	/**
	 * При удалении записи ленты.
	 * Источник: classes/mysql/log.php.
	 */
	public static function OnSocNetLogDelete($ID, $logFields)
	{
	}

	/**
	 * После изменения комментария ленты.
	 * Источник: classes/mysql/log_comments.php.
	 */
	public static function OnAfterSocNetLogCommentUpdate($ID, $arFields)
	{
	}

	/**
	 * При сборе типов служебных записей.
	 * Источник: lib/commentaux/createentity.php.
	 */
	public static function onCommentAuxGetPostTypeList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе типов служебных комментариев.
	 * Источник: lib/commentaux/createentity.php.
	 */
	public static function onCommentAuxGetCommentTypeList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед увеличением счётчика комментариев.
	 * Источник: lib/component/logentry.php.
	 */
	public static function OnBeforeSocNetLogCommentCounterIncrement($logFields)
	{
	}

	/**
	 * При завершении обработки просмотра содержимого. Параметры userId, commentsTaskIdList.
	 * Источник: lib/item/usercontentview.php.
	 */
	public static function onContentFinalizeView(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении данных группы для индексации. Параметры groupId.
	 * Источник: lib/item/workgroup.php.
	 */
	public static function onWorkgroupIndexGetContent(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При выборе поставщика записи ленты. Параметры entityType.
	 * Источник: lib/livefeed/provider.php.
	 */
	public static function onLogProviderGetProvider(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При получении ID содержимого записи ленты. Параметры eventFields.
	 * Источник: lib/livefeed/provider.php.
	 */
	public static function onLogProviderGetContentId(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При учёте просмотра содержимого.
	 * Источник: lib/livefeed/provider.php.
	 */
	public static function onContentViewed(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе классов записей ленты коллабы.
	 * Источник: lib/Collab/Log/CollabLogEntryBuilderFromEntityObject.php.
	 */
	public static function onCollabLogEntryClassesFetch()
	{
	}

	/**
	 * При обработке фильтра ленты.
	 * Источник: lib/component/loglist/param.php.
	 */
	public static function OnSonetLogFilterProcess($presetFilterTopId, $presetFilterId, $presetTopFiltersList, $presetFiltersList)
	{
	}

	/**
	 * При построении сортировки ленты.
	 * Источник: lib/component/loglist/processor.php.
	 */
	public static function OnBuildSocNetLogOrder(&$order, $params)
	{
	}

	/**
	 * При построении фильтра ленты.
	 * Источник: lib/component/loglist/processor.php.
	 */
	public static function OnBuildSocNetLogFilter(&$filter, &$filterParams, &$params)
	{
	}

	/**
	 * После получения данных пользовательского поля Диска.
	 * Источник: lib/component/loglist/processor.php.
	 */
	public static function OnAfterFetchDiskUfEntity($diskUFEntityList)
	{
	}

	/**
	 * При отметке всей ленты пространства прочитанной. Параметры userId, groupId, imChatId.
	 * Источник: lib/internals/livefeed/counter/countercontroller.php.
	 */
	public static function onSpaceLiveFeedReadAll(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении избранного. Ключи USER_ID, LOG_ID и OPERATION.
	 * Источник: classes/mysql/log_favorites.php.
	 */
	public static function OnSonetLogFavorites($params)
	{
	}

	/**
	 * При подготовке уведомления о комментарии форума.
	 * Источник: classes/general/log_forum_comments.php.
	 */
	public static function OnForumCommentIMNotify($entityType, $entityId, $messageFields)
	{
	}

	/**
	 * При получении данных представления профиля.
	 * Источник: classes/general/user.php.
	 */
	public static function OnGetProfileView($currentUserId, $arUser, $siteId, $arContext, $flag)
	{
	}

	/**
	 * После добавления комментария через почтовую интеграцию. Ключи SITE_ID и COMMENT_ID в params.
	 * Источник: lib/internals/mailhandler.php.
	 */
	public static function OnAfterSocNetLogEntryCommentAdd($logFields, $params)
	{
	}

	/**
	 * При сбросе счётчика ленты.
	 * Источник: lib/component/loglist/counter.php.
	 */
	public static function OnSonetLogCounterClear($counterType, $lastLogTimestamp)
	{
	}

	/**
	 * Перед получением прав на запись ленты. Ключ LOG_ID в params.
	 * Источник: lib/controller/livefeed/logentry.php.
	 */
	public static function OnBeforeSocNetLogEntryGetRights($params, &$rightsList)
	{
	}

	/**
	 * После сохранения пользовательских настроек записи блога. Последние два аргумента — пустые строки.
	 * Источник: lib/controller/livefeed/blogpost/important.php.
	 */
	public static function OnAfterCBlogUserOptionsSet($options, $unused1, $unused2)
	{
	}

	/**
	 * Перед заполнением фильтра ленты.
	 * Источник: lib/helper/ui/discussions/discussionsfilterold.php.
	 */
	public static function OnBeforeSonetLogFilterFill(&$pageParamsToClear, &$presetFiltersTop, &$presetFilters, &$allItemTitle)
	{
	}

	/**
	 * При подготовке содержимого комментария к индексации.
	 * Источник: lib/item/logindex.php.
	 */
	public static function onLogCommentIndexGetContent(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При подготовке содержимого записи ленты к индексации.
	 * Источник: lib/item/logindex.php.
	 */
	public static function onLogIndexGetContent(\Bitrix\Main\Event $event)
	{
	}
}
