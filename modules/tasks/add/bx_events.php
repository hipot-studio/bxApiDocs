<?php

/**
 * Подсказки IDE по событиям модуля tasks.
 * D7-обработчик при обычной регистрации получает объект события.
 * Через методы регистрации с суффиксом Compatible передаются значения его параметров.
 *
 * @link https://dev.1c-bitrix.ru/api_help/tasks/events/index.php
 */
class _CEventsTasks
{
	/**
	 * При перемещении пункта чек-листа.
	 * Источник: ../classes/general/checklistitem.php.
	 */
	public static function OnCheckListItemMoveItem($selectedItemId, $insertAfterItemId)
	{
	}

	/**
	 * При обновлении отметки о просмотре задачи. Параметры taskId, userId.
	 * Источник: ../classes/general/task.php.
	 */
	public static function onTaskUpdateViewed(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После регистрации комментария к задаче для REST.
	 * Источник: ../lib/V2/Internal/Integration/Rest/Service/CommentEventService.php.
	 */
	public static function OnAfterCommentAdd($messageId, $fields)
	{
	}

	/**
	 * Перед добавлением записи затраченного времени. Возврат false отменяет операцию.
	 * Источник: ../lib/V2/Internal/Service/Task/ElapsedTimeService.php.
	 */
	public static function OnBeforeTaskElapsedTimeAdd(&$fields)
	{
	}

	/**
	 * После добавления записи затраченного времени. Позиционные параметры: id, fields.
	 * Источник: ../lib/V2/Internal/Service/Task/ElapsedTimeService.php.
	 */
	public static function OnTaskElapsedTimeAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением записи затраченного времени. Возврат false отменяет операцию.
	 * Источник: ../lib/V2/Internal/Service/Task/ElapsedTimeService.php.
	 */
	public static function OnBeforeTaskElapsedTimeUpdate($id, $oldFields, &$fields)
	{
	}

	/**
	 * После изменения записи затраченного времени. Позиционные параметры: id, fields.
	 * Источник: ../lib/V2/Internal/Service/Task/ElapsedTimeService.php.
	 */
	public static function OnTaskElapsedTimeUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением записи затраченного времени. Возврат false отменяет операцию.
	 * Источник: ../lib/V2/Internal/Service/Task/ElapsedTimeService.php.
	 */
	public static function OnBeforeTaskElapsedTimeDelete($id, $fields)
	{
	}

	/**
	 * После удаления записи затраченного времени.
	 * Источник: ../lib/V2/Internal/Service/Task/ElapsedTimeService.php.
	 */
	public static function OnTaskElapsedTimeDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении признака избранного. Позиционные параметры: taskId, userId, isFavorite.
	 * Источник: ../lib/V2/Internal/Service/Task/Favorite/Action/RunToggleEvent.php.
	 */
	public static function OnTaskToggleFavorite(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед отправкой уведомления о задаче.
	 * Источник: ../classes/general/tasknotifications.php.
	 */
	public static function OnBeforeTaskNotificationSend($eventData)
	{
	}

	/**
	 * После добавления напоминания.
	 * Источник: ../lib/V2/Internal/Service/Task/ReminderService.php.
	 */
	public static function OnTaskReminderAdd($id, $fields)
	{
	}

	/**
	 * При изменении пользовательской настройки задачи. Параметры taskId, userId, option, added.
	 * Источник: ../lib/V2/Internal/Service/Task/Option/Action/Delete/RunDeleteEvent.php.
	 */
	public static function onTaskUserOptionChanged(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При изменении эффективности потока. Параметры flow, efficiencyBefore.
	 * Источник: ../lib/Flow/Efficiency/EfficiencyService.php.
	 */
	public static function onFlowEfficiencyChanged(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед созданием потока задач. Параметры command.
	 * Источник: ../lib/Flow/Control/Command/AddCommandHandler.php.
	 */
	public static function onBeforeTasksFlowAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После создания потока задач. Параметры flow.
	 * Источник: ../lib/Flow/Control/Command/AddCommandHandler.php.
	 */
	public static function onAfterTasksFlowAdd(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед удалением потока задач. Параметры command.
	 * Источник: ../lib/Flow/Control/Command/DeleteCommandHandler.php.
	 */
	public static function onBeforeTasksFlowDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После удаления потока задач. Параметры flow.
	 * Источник: ../lib/Flow/Control/Command/DeleteCommandHandler.php.
	 */
	public static function onAfterTasksFlowDelete(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед изменением потока задач. Параметры command.
	 * Источник: ../lib/Flow/Control/Command/UpdateCommandHandler.php.
	 */
	public static function onBeforeTasksFlowUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После изменения потока задач. Параметры flow.
	 * Источник: ../lib/Flow/Control/Command/UpdateCommandHandler.php.
	 */
	public static function onAfterTasksFlowUpdate(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После сбора данных потока. Параметры flowId.
	 * Источник: ../lib/Flow/Integration/AI/Stepper/FlowCollector.php.
	 */
	public static function onFlowDataCollected(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * При подготовке контекстного меню задачи.
	 * Источник: ../lib/grid/task/row/action.php.
	 */
	public static function onTasksBuildContextMenu($menuId, $task, &$actions)
	{
	}

	/**
	 * После запуска спринта.
	 * Источник: ../lib/scrum/service/sprintservice.php.
	 */
	public static function OnAfterSprintStart($params)
	{
	}

	/**
	 * После завершения спринта.
	 * Источник: ../lib/scrum/service/sprintservice.php.
	 */
	public static function OnAfterSprintFinish($params)
	{
	}

	/**
	 * После добавления задачи.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Add/RunAddEvent.php.
	 */
	public static function OnTaskAdd($taskId, &$fields, $parameters)
	{
	}

	/**
	 * Перед добавлением задачи. Возврат false отменяет операцию.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Add/RunBeforeAddEvent.php.
	 */
	public static function OnBeforeTaskAdd(&$fields)
	{
	}

	/**
	 * Перед удалением задачи. Возврат false отменяет операцию.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Delete/RunBeforeDeleteEvent.php.
	 */
	public static function OnBeforeTaskDelete($taskId, $fullTaskData, $options)
	{
	}

	/**
	 * После удаления задачи.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Delete/RunDeleteEvent.php.
	 */
	public static function OnTaskDelete($taskId, $parameters)
	{
	}

	/**
	 * Перед изменением задачи. Возврат false отменяет операцию.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Update/RunBeforeUpdateEvent.php.
	 */
	public static function OnBeforeTaskUpdate($taskId, &$fields, &$eventTaskData)
	{
	}

	/**
	 * При внутреннем обновлении задачи. Параметры before, after.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Update/RunInternalEvent.php.
	 */
	public static function onTaskUpdateInternal(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * После обновления задачи.
	 * Источник: ../lib/V2/Internal/Service/Task/Action/Update/RunUpdateEvent.php.
	 */
	public static function OnTaskUpdate($taskId, &$fields, &$eventTaskData)
	{
	}

	/**
	 * Перед удалением шаблона задачи.
	 * Источник: ../lib/V2/Internal/Service/Template/Action/Delete/RunBeforeDeleteEvent.php.
	 */
	public static function OnBeforeTaskTemplateDelete($templateId, $fullTemplateData)
	{
	}

	/**
	 * При удалении шаблона задачи.
	 * Источник: ../lib/V2/Internal/Service/Template/Action/Delete/RunDeleteEvent.php.
	 */
	public static function OnTaskTemplateDelete($templateId, $fullTemplateData)
	{
	}

	/**
	 * Событие карты разрешённых действий из справочника. Точка отправки в локальном ядре не найдена.
	 */
	public static function OnBaseAllowedActionsMapInit()
	{
	}
}
