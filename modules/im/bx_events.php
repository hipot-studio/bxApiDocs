<?php
/**
 * 
 * Класс-контейнер событий модуля <b>im</b>
 * 
 * OnBeforeMessagesAdd и OnAfterDeleteMessage указаны в справочнике; точки отправки под этими именами в локальной копии не найдены. Для OnAfterChatRead используется совместимый отправитель, передающий один массив полей.
 *
 * @link https://dev.1c-bitrix.ru/api_help/im/events/index.php
 */
class _CEventsIm {
/**
 * после добавления сообщения
 * <i>Вызывается в методе:</i><br>
 * CIMMessenger::Add<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterMessagesAdd($messageId, $arFields){}

/**
 * перед добавлением сообщения
 * <i>Вызывается в методе:</i><br>
 * CIMMessage::Add<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnBeforeMessagesAdd(){}

/**
 * после подтверждения уведомления
 * <i>Вызывается в методе:</i><br>
 * CIMNotify::Confirm<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterConfirmNotify($module, $tag, $value, $notification, $resultMessages){}

/**
 * перед подтверждением уведомления
 * <i>Вызывается в методе:</i><br>
 * CIMNotify::Confirm<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnBeforeConfirmNotify($module, $tag, $value, $notification){}

/**
 * после удаления уведомления
 * <i>Вызывается в методе:</i><br>
 * CIMNotify::DeleteWithCheck<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterDeleteNotify($notifyId, $notify){}

/**
 * после добавления уведомления
 * <i>Вызывается в методе:</i><br>
 * CIMMessenger::Add<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterNotifyAdd($messageId, $arFields){}

/**
 * после удаления сообщения
 * <i>Вызывается в методе:</i><br>
 * CIMMessage::Delete<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterDeleteMessage(){}

/**
 * после получения контакт листа
 * <i>Вызывается в методе:</i><br>
 * CIMContactList::GetList<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterContactListGetList(&$arContactList){}

/**
 * <p>Результат:</p> <p><img src="//opt-560835.ssl.1c-bitrix-cdn.ru/upload/api_help/main/OnBeforeMessageNotifyAdd.png?145018767331985"></p> <br><br>
 *
 *
 * @return mixed 
 *
 * <h4>Example</h4> 
 * <pre bgcolor="#323232" style="padding:5px;">
 * AddEventHandler("im", "OnBeforeMessageNotifyAdd", "___OnBeforeMessageNotifyAdd");
 * function ___OnBeforeMessageNotifyAdd($arFields)
 * {
 *     global $USER;
 * 
 *     if(!$USER-&gt;IsAdmin() &amp;&amp; $arFields['MESSAGE_TYPE'] == 'P')
 *     {
 *         $imMaxMessagePerDay = 10;
 * 
 *         $date = date('Ymd');
 *         $_SESSION['IM_ANTI_SPAM'][$date]++;
 *         if ($_SESSION['IM_ANTI_SPAM'][$date] &gt; $imMaxMessagePerDay)
 *         {
 *             return Array(
 *                 'reason' =&gt; 'Вы не можете отправлять более 10 сообщений в день',
 *                 'result' =&gt; false,
 *             );
 *         }
 *     }
 * }Результат:<img src="//opt-560835.ssl.1c-bitrix-cdn.ru/upload/api_help/main/OnBeforeMessageNotifyAdd.png?145018767331985">
 * </pre>
 *
 *
 * @static
 * @link http://dev.1c-bitrix.ru/api_help/im/events/onbeforemessagenotifyadd.php
 * @author Bitrix
 */
	public static function OnBeforeMessageNotifyAdd(&$compatibleFields){}

/**
 * после редактирования сообщения
 * <i>Вызывается в методе:</i><br>
 * CIMMessenger::Update<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterMessagesUpdate($messageId, $messageFields, $updateFlags){}

/**
 * после удаления сообщения
 * <i>Вызывается в методе:</i><br>
 * CIMMessenger::Delete<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterMessagesDelete($id, $messageForEvent, $deleteFlags){}

/**
 * после загрузки файла
 * <i>Вызывается в методе:</i><br>
 * CIMDisk::UploadFile<br><br>
 * 
 * 
 * @link http://dev.1c-bitrix.ru/api_help/im/events/index.php
 * @author Bitrix
 */
	public static function OnAfterFileUpload($arFields){}

/**
 * Событие вызывается после прочтения чата.
 *
 *
 * @param array $arFields  Массив параметров чата.
 *
 * @return mixed 
 *
 * @static
 * @link http://dev.1c-bitrix.ru/api_help/im/events/onafterchatread.php
 * @author Bitrix
 */
	public static function OnAfterChatRead($arFields){}

	/**
	 * При обработке внешнего упоминания бота.
	 * Источник: lib/bot.php.
	 */
	public static function onImBotExternalMention($eventParams)
	{
	}

	/**
	 * Когда бот покидает чат.
	 * Источник: lib/bot.php.
	 */
	public static function onImBotLeaveChat($bot, $dialogId, $leaveFields)
	{
	}

	/**
	 * При запуске звонка.
	 * Источник: classes/general/im_call.php.
	 */
	public static function OnCallStart($arConfig)
	{
	}

	/**
	 * При переименовании чата.
	 * Источник: classes/general/im_chat.php.
	 */
	public static function OnChatRename($chatId, $title, $entityType, $entityId, $userId)
	{
	}

	/**
	 * После удаления записи из списка недавних диалогов. Параметры user_id.
	 * Источник: classes/general/im_contact_list.php.
	 */
	public static function OnAfterRecentDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При передаче записи звонка с Диска. Параметры DISK_ID, CHAT, ID, TITLE, ENTITY_TYPE, ENTITY_ID, USER_ID.
	 * Источник: classes/general/im_disk.php.
	 */
	public static function onDiskRecordShare(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При подготовке данных реакции на сообщение.
	 * Источник: classes/general/im_event.php.
	 */
	public static function OnGetMessageRatingVote(&$arParams, &$bForMail)
	{
	}

	/**
	 * При голосовании по сессии чата.
	 * Источник: classes/general/im_messenger.php.
	 */
	public static function OnSessionVote($arFields)
	{
	}

	/**
	 * При изменении реакции на сообщение.
	 * Источник: classes/general/im_messenger.php.
	 */
	public static function OnAfterMessagesLike($arFields)
	{
	}

	/**
	 * При обработке ответа на уведомление.
	 * Источник: classes/general/im_notify.php.
	 */
	public static function OnAnswerNotify($module, $tag, $text, $notification)
	{
	}

	/**
	 * При смене статуса пользователя. Параметры USER_ID, STATUS, COLOR, IDLE, MOBILE_LAST_DATE, DESKTOP_LAST_DATE, PREVIOUS_VALUES.
	 * Источник: classes/general/im_status.php.
	 */
	public static function onStatusSet(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При создании звонка. Параметры id, type, scheme, initiatorId, provider, entityType, entityId, startDate, publicId, chatId.
	 * Источник: lib/call/call.php.
	 */
	public static function onCallCreate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При смене состояния участника звонка. Параметры callId, userId, oldState, newState.
	 * Источник: lib/call/calluser.php.
	 */
	public static function OnCallUserStateChange(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При сборе схем уведомлений.
	 * Источник: lib/Configuration/Notification.php.
	 */
	public static function OnGetNotifySchema()
	{
	}

	/**
	 * При передаче файла с Диска в чат. Параметры FILE_SOURCE, DISK_ID, CHAT, ID, TITLE, ENTITY_TYPE, ENTITY_ID, USER_ID.
	 * Источник: lib/disk/sender.php.
	 */
	public static function onDiskShare(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При добавлении участника чата. Параметры CHAT_ID, NEW_USERS, CHAT, ENTITY_TYPE, ENTITY_ID.
	 * Источник: lib/V2/Chat.php.
	 */
	public static function OnChatUserAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении ролей пользователей чата.
	 * Источник: lib/V2/Controller/Chat.php.
	 */
	public static function OnChangeUserRoles(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При удалении участника чата.
	 * Источник: lib/V2/Chat.php.
	 */
	public static function OnChatUserDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При обновлении состояния мессенджера.
	 * Источник: lib/V2/UpdateState.php.
	 */
	public static function OnUpdateState(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После прочтения сообщений личного диалога.
	 * Источник: lib/V2/Chat/PrivateChat.php.
	 */
	public static function OnAfterUserRead($arFields)
	{
	}

	/**
	 * При сборе типов параметров сообщений.
	 * Источник: lib/V2/Message/Params.php.
	 */
	public static function OnMessageParamTypesInit(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При начале ввода сообщения.
	 * Источник: lib/V2/Chat/InputAction/Action.php.
	 */
	public static function OnStartWriting($eventParams)
	{
	}

	/**
	 * При сборе параметров чата.
	 * Источник: lib/V2/Chat/Param/Params.php.
	 */
	public static function OnChatParamInit(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением сообщения в чат.
	 * Источник: lib/V2/Message/Send/SendingService.php.
	 */
	public static function OnBeforeChatMessageAdd($compatibleFields, $compatibleChatFields)
	{
	}

	/**
	 * После добавления сообщения или уведомления.
	 * Источник: lib/V2/Message/Send/SendingService.php.
	 */
	public static function OnAfterMessageNotifyAdd($messageId, $compatibleFields)
	{
	}
}
