<?php
/**
 * 
 * Класс-контейнер событий модуля <b>forum</b>.
 * GetAuditTypesForum регистрируется для main. События комментариев D7 передают объект Event.
 * Для onMessageModerate D7-отправитель из lib/comments/comment.php передаёт объект Event при обычной регистрации.
 * Для событий сообщений legacy API может передавать также ID или поля по ссылке, см. classes/general/message.php и classes/mysql/message.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * 
 */
class _CEventsForum {
/**
 * <i>Вызывается в методе:</i><br>
 * CEventForum::GetAuditTypes<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function GetAuditTypesForum(){}

/**
 * после удаления форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/delete.php">CForumNew::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function OnAfterForumDelete($ID){}

/**
 * после добавления форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/add.php">CForumNew::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterForumAdd(&$ID, &$arFields){}

/**
 * после редактирования форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/update.php">CForumNew::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterForumUpdate($ID, $arFields){}

/**
 * после добавления группы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumgroup/add.php">CForumGroup::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterGroupForumsAdd($ID, $arFields){}

/**
 * после редактирования группы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumgroup/update.php">CForumGroup::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterGroupForumsUpdate($ID, $arFields){}

/**
 * после добавления сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforummessage/add.php">CForumMessage::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterMessageAdd($ID, $arMessage, $arTopic, $arForum, $arFields){}

/**
 * после удаления сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforummessage/delete.php">CForumMessage::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterMessageDelete($ID, $arMessage){}

/**
 * после редактирования сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforummessage/update.php">CForumMessage::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterMessageUpdate($ID, $arFields, $arMessagePrev){}

/**
 * после копирования персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * CForumPrivateMessage::Copy<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterPMCopy($result, &$arFields){}

/**
 * после отправки персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * CForumPrivateMessage::Send<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterPMSend($result, &$arFields){}

/**
 * после добавления темы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumtopic/add.php">CForumTopic::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterTopicAdd($ID, $arFields){}

/**
 * после удаления темы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumtopic/delete.php">CForumTopic::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterTopicDelete(&$ID, &$arTopic){}

/**
 * после редактирования темы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumtopic/update.php">CForumTopic::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterTopicUpdate($ID, $arFields, $extra){}

/**
 * после добавления пользователя форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumuser/add.php">CForumUser::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterUserAdd($ID, $arFields){}

/**
 * после удаления пользователя форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumuser/delete.php">CForumUser::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterUserDelete($ID){}

/**
 * после редактирования пользователя форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumuser/update.php">CForumUser::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onAfterUserUpdate($ID, $arFields){}

/**
 * перед добавлением форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/add.php">CForumNew::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeForumAdd(&$arFields){}

/**
 * перед удалением форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/delete.php">CForumNew::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function OnBeforeForumDelete(&$ID){}

/**
 * перед редактированием форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/update.php">CForumNew::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeForumUpdate(&$ID, &$arFields){}

/**
 * перед созданием группы форумов.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumgroup/add.php">CForumGroup::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeGroupForumsAdd(&$arFields){}

/**
 * перед редактированием группы форумов.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumgroup/update.php">CForumGroup::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeGroupForumsUpdate(&$ID, &$arFields){}

/**
 * перед отправкой сообщения на почту.
 * <i>Вызывается в методе:</i><br>
 * CForumMessage::SendMailMessage<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeMailMessageSend(&$mailTemplate, &$arForumSites, &$arFields, $arForum, $arTopic, $arMessage){}

/**
 * перед добавлением сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforummessage/add.php">CForumMessage::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeMessageAdd(&$arFields, &$strUploadDir){}

/**
 * перед удалением сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforummessage/delete.php">CForumMessage::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeMessageDelete($ID, $arMessage){}

/**
 * перед редактированием сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforummessage/update.php">CForumMessage::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeMessageUpdate($ID, &$arFields, &$strUploadDir){}

/**
 * перед копированием персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * CForumPrivateMessage::Copy<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforePMCopy($ID, &$list, &$arFields){}

/**
 * перед удалением персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumprivatemessage/delete.php">CForumPrivateMessage::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforePMDelete($ID, &$arFields){}

/**
 * перед чтением персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * CForumPrivateMessage::MakeRead<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforePMMakeRead($ID, &$resFields){}

/**
 * перед отправкой персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumprivatemessage/send.php">CForumPrivateMessage::Send</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforePMSend(&$arFields){}

/**
 * перед редактированием персонального сообщения.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumprivatemessage/update.php">CForumPrivateMessage::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforePMUpdate($ID, &$arFields){}

/**
 * перед добавлением темы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumtopic/add.php">CForumTopic::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeTopicAdd(&$arFields){}

/**
 * перед удалением темы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumtopic/delete.php">CForumTopic::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeTopicDelete($ID, $arTopic){}

/**
 * перед редактированием темы форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumtopic/update.php">CForumTopic::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeTopicUpdate($ID, &$arFields, $arTopic){}

/**
 * перед добавлением пользователя форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumuser/add.php">CForumUser::Add</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeUserAdd(&$arFields){}

/**
 * перед удалением пользователя форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumuser/delete.php">CForumUser::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeUserDelete($ID){}

/**
 * перед редактированием пользователя форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumuser/update.php">CForumUser::Update</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onBeforeUserUpdate($ID, &$arFields){}

/**
 * при удалении форума.
 * <i>Вызывается в методе:</i><br>
 * <a href="http://dev.1c-bitrix.ru/api_help/forum/developer/cforumnew/delete.php">CForumNew::Delete</a><br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function OnForumDelete(&$ID){}

/**
 * при модерировании сообщения форума.
 * <i>Вызывается в методе:</i><br>
 * ForumModerateMessage<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/forum/events/index.php
 * @author Bitrix
 */
	public static function onMessageModerate($ID, $TYPE, $arMessage, $arTopic){}

	/**
	 * При сборе обработчиков обновления БД форума.
	 *
	 * Источник: tools/dbtools.php.
	 */
	public static function CollectDBUpdater()
	{
	}

	/**
	 * При подготовке сообщения к индексации. Возврат false пропускает индексацию.
	 *
	 * Источник: lib/integration/search/message.php.
	 */
	public static function onMessageIsIndexed($messageId, $message, &$searchFields)
	{
	}

	/**
	 * После изменения прав групп на форум.
	 *
	 * Источник: lib/forum.php.
	 */
	public static function onAfterPermissionSet($forumId, $groups)
	{
	}

	/**
	 * Перед сохранением настроек пользователя форума. Возврат false отменяет операцию.
	 *
	 * Источник: lib/user.php.
	 */
	public static function onBeforeUserEdit($forumUserId, $userId, &$fields)
	{
	}

	/**
	 * После сохранения настроек пользователя форума.
	 *
	 * Источник: lib/user.php.
	 */
	public static function onAfterUserEdit($forumUserId, $userId, $fields)
	{
	}

	/**
	 * После физического удаления личного сообщения.
	 *
	 * Источник: classes/general/private_message.php.
	 */
	public static function onAfterPMDelete($ID, &$arFields)
	{
	}

	/**
	 * После перемещения личного сообщения в корзину.
	 *
	 * Источник: classes/general/private_message.php.
	 */
	public static function onAfterPMTrash($ID, &$arFields)
	{
	}

	/**
	 * При инициализации компонента forum.comments.
	 *
	 * Источник: install/components/bitrix/forum.comments/class.php.
	 */
	public static function OnCommentsInit(&$component)
	{
	}

	/**
	 * При обработке ошибок компонента forum.comments.
	 *
	 * Источник: install/components/bitrix/forum.comments/class.php.
	 */
	public static function OnCommentError(&$component)
	{
	}

	/**
	 * Перед выводом отрисованного шаблона комментариев.
	 *
	 * Источник: install/components/bitrix/forum.comments/class.php.
	 */
	public static function OnCommentsDisplayTemplate(&$output, $arParams, $arResult)
	{
	}

	/**
	 * При завершении обработки запроса компонента forum.comments.
	 *
	 * Источник: install/components/bitrix/forum.comments/class.php.
	 */
	public static function OnCommentsFinished(&$component)
	{
	}

	/**
	 * При предпросмотре комментария.
	 *
	 * Источник: install/components/bitrix/forum.comments/class.php.
	 */
	public static function OnCommentPreview($component)
	{
	}

	/**
	 * Перед записью комментария через компонент. Возврат false добавляет ошибку.
	 *
	 * Источник: install/components/bitrix/forum.comments/class.php.
	 */
	public static function OnCommentSave($entityType, $entityId, $messageId, &$post)
	{
	}

	/**
	 * После открытия темы. Параметры 0 и 1 содержат ID и данные темы.
	 *
	 * Источник: lib/topic.php.
	 */
	public static function onTopicOpen(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После закрытия темы. Параметры 0 и 1 содержат ID и данные темы.
	 *
	 * Источник: lib/topic.php.
	 */
	public static function onTopicClose(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При модерации темы. Параметры 0 и 1 содержат ID и данные темы.
	 *
	 * Источник: lib/topic.php.
	 */
	public static function onTopicModerate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При просмотре комментария к задаче интеграцией с соцсетью.
	 * Параметры userId, taskId и commentId.
	 *
	 * Источник: lib/integration/socialnetwork/contentviewhandler.php.
	 */
	public static function onTaskCommentContentViewed(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед созданием темы комментариев. Параметры 0–3 содержат тип и ID сущности, данные сообщения и изменяемые поля темы.
	 *
	 * Источник: lib/comments/baseobject.php.
	 */
	public static function OnCommentTopicAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После создания темы комментариев. Параметры 0–2 содержат тип и ID сущности и ID темы.
	 *
	 * Источник: lib/comments/baseobject.php.
	 */
	public static function OnAfterCommentTopicAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением комментария. Параметры 0–2 содержат тип и ID сущности,
	 * а также входные поля комментария. Результат, отличный от SUCCESS, прерывает добавление.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnBeforeCommentAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После добавления комментария. Параметры 0 и 1 содержат тип и ID сущности.
	 * Параметр 2 содержит TOPIC_ID, MESSAGE_ID, PARAMS, MESSAGE и AUX_DATA.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnAfterCommentAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением комментария. Параметры 0 и 1 содержат тип и ID сущности.
	 * Параметр 2 содержит TOPIC_ID, MESSAGE_ID, PARAMS, ACTION и MESSAGE.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnBeforeCommentUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения, удаления или модерации комментария.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnAfterCommentUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением комментария. Параметры 0 и 1 содержат тип и ID сущности.
	 * Параметр 2 содержит TOPIC_ID, MESSAGE_ID, MESSAGE, ACTION и USER_ID.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnBeforeCommentDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления комментария.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnCommentDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед модерацией комментария. Параметры 0 и 1 содержат тип и ID сущности.
	 * Параметр 2 содержит TOPIC_ID, MESSAGE_ID, MESSAGE, ACTION и PARAMS.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnBeforeCommentModerate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После модерации комментария.
	 *
	 * Источник: lib/comments/comment.php.
	 */
	public static function OnCommentModerate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе дополнительных типов сущностей для комментариев.
	 *
	 * Источник: lib/comments/entity.php.
	 */
	public static function onBuildAdditionalEntitiesList(\Bitrix\Main\Event $event)
	{
	}
}
