<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\Task;
use Bitrix\Tasks\Access;
use Bitrix\Tasks\Flow\Access\FlowAction;

class ActionDictionary
{
	public const TASK_ACTIONS = [
		'read' => Access\ActionDictionary::ACTION_TASK_READ,
		'edit' => Access\ActionDictionary::ACTION_TASK_EDIT,
		'remove' => Access\ActionDictionary::ACTION_TASK_REMOVE,
		'complete' => Access\ActionDictionary::ACTION_TASK_COMPLETE,
		'approve' => Access\ActionDictionary::ACTION_TASK_APPROVE,
		'disapprove' => Access\ActionDictionary::ACTION_TASK_DISAPPROVE,
		'start' => Access\ActionDictionary::ACTION_TASK_START,
		'take' => Access\ActionDictionary::ACTION_TASK_TAKE,
		'delegate' => Access\ActionDictionary::ACTION_TASK_DELEGATE,
		'defer' => Access\ActionDictionary::ACTION_TASK_DEFER,
		'renew' => Access\ActionDictionary::ACTION_TASK_RENEW,
		'deadline' => Access\ActionDictionary::ACTION_TASK_DEADLINE,
		'datePlan' => Access\ActionDictionary::ACTION_TASK_DATE_PLAN,
		'changeDirector' => Access\ActionDictionary::ACTION_TASK_CHANGE_DIRECTOR,
		'changeResponsible' => Access\ActionDictionary::ACTION_TASK_CHANGE_RESPONSIBLE,
		'changeAccomplices' => Access\ActionDictionary::ACTION_TASK_CHANGE_ACCOMPLICES,
		'pause' => Access\ActionDictionary::ACTION_TASK_PAUSE,
		'timeTracking' => Access\ActionDictionary::ACTION_TASK_TIME_TRACKING,
		'mark' => Access\ActionDictionary::ACTION_TASK_RATE,
		'changeStatus' => Access\ActionDictionary::ACTION_TASK_CHANGE_STATUS,
		'reminder' => Access\ActionDictionary::ACTION_TASK_REMINDER,
		'addAuditors' => Access\ActionDictionary::ACTION_TASK_ADD_AUDITORS,
		'elapsedTime' => Access\ActionDictionary::ACTION_TASK_ELAPSED_TIME,
		'favorite' => Access\ActionDictionary::ACTION_TASK_FAVORITE,
		'checklistAdd' => Access\ActionDictionary::ACTION_CHECKLIST_ADD,
		'checklistEdit' => Access\ActionDictionary::ACTION_CHECKLIST_EDIT,
		'checklistSave' => Access\ActionDictionary::ACTION_CHECKLIST_SAVE,
		'checklistToggle' => Access\ActionDictionary::ACTION_CHECKLIST_TOGGLE,
		'automate' => Access\ActionDictionary::ACTION_TASK_ROBOT_EDIT,
		'resultEdit' => Access\ActionDictionary::ACTION_RESULT_EDIT,
		'completeResult' => Access\ActionDictionary::ACTION_TASK_COMPLETE_RESULT,
		'removeResult' => Access\ActionDictionary::ACTION_RESULT_REMOVE,
		'resultRead' => Access\ActionDictionary::ACTION_RESULT_READ,
		'admin' => Access\ActionDictionary::ACTION_TASK_ADMIN,
		'watch' => Access\ActionDictionary::ACTION_TASK_READ,
		'mute' => Access\ActionDictionary::ACTION_TASK_READ,
		'createSubtask' => Access\ActionDictionary::ACTION_TASK_CREATE_SUB_TASK,
		'copy' => Access\ActionDictionary::ACTION_TASK_COPY,
		'saveAsTemplate' => Access\ActionDictionary::ACTION_TASK_SAVE_AS_TEMPLATE,
		'attachFile' => Access\ActionDictionary::ACTION_TASK_ATTACH_FILE,
		'detachFile' => Access\ActionDictionary::ACTION_TASK_DETACH_FILE,
		'detachParent' => Access\ActionDictionary::ACTION_TASK_DETACH_PARENT,
		'createGanttDependence' => Access\ActionDictionary::ACTION_TASK_CREATE_GANTT_DEPENDENCE,
		'createResult' => Access\ActionDictionary::ACTION_TASK_READ,
		'sort' => Access\ActionDictionary::ACTION_TASK_SORT,
	];

	public const SUBTASK_ACTIONS = [
		'deadline' => Access\ActionDictionary::ACTION_TASK_DEADLINE,
		'detachParent' => Access\ActionDictionary::ACTION_TASK_DETACH_PARENT,
		'delegate' => Access\ActionDictionary::ACTION_TASK_DELEGATE,
		'changeResponsible' => Access\ActionDictionary::ACTION_TASK_CHANGE_RESPONSIBLE,
		'start' => Access\ActionDictionary::ACTION_TASK_START,
		'complete' => Access\ActionDictionary::ACTION_TASK_COMPLETE,
		'defer' => Access\ActionDictionary::ACTION_TASK_DEFER,
		'pause' => Access\ActionDictionary::ACTION_TASK_PAUSE,
		'renew' => Access\ActionDictionary::ACTION_TASK_RENEW,
		'createSubtask' => Access\ActionDictionary::ACTION_TASK_CREATE_SUB_TASK,
		'remove' => Access\ActionDictionary::ACTION_TASK_REMOVE,
	];

	public const RELATED_TASK_ACTIONS = [
		'deadline' => Access\ActionDictionary::ACTION_TASK_DEADLINE,
		'detachRelated' => Access\ActionDictionary::ACTION_TASK_DETACH_RELATED,
		'detachParent' => Access\ActionDictionary::ACTION_TASK_DETACH_PARENT,
		'delegate' => Access\ActionDictionary::ACTION_TASK_DELEGATE,
		'changeResponsible' => Access\ActionDictionary::ACTION_TASK_CHANGE_RESPONSIBLE,
		'start' => Access\ActionDictionary::ACTION_TASK_START,
		'complete' => Access\ActionDictionary::ACTION_TASK_COMPLETE,
		'defer' => Access\ActionDictionary::ACTION_TASK_DEFER,
		'pause' => Access\ActionDictionary::ACTION_TASK_PAUSE,
		'renew' => Access\ActionDictionary::ACTION_TASK_RENEW,
		'createSubtask' => Access\ActionDictionary::ACTION_TASK_CREATE_SUB_TASK,
		'remove' => Access\ActionDictionary::ACTION_TASK_REMOVE,
	];

	public const GANTT_TASK_ACTIONS = [
		'changeDependence' => Access\ActionDictionary::ACTION_TASK_CHANGE_GANTT_DEPENDENCE,
		'start' => Access\ActionDictionary::ACTION_TASK_START,
		'complete' => Access\ActionDictionary::ACTION_TASK_COMPLETE,
		'defer' => Access\ActionDictionary::ACTION_TASK_DEFER,
		'pause' => Access\ActionDictionary::ACTION_TASK_PAUSE,
		'renew' => Access\ActionDictionary::ACTION_TASK_RENEW,
		'createSubtask' => Access\ActionDictionary::ACTION_TASK_CREATE_SUB_TASK,
		'remove' => Access\ActionDictionary::ACTION_TASK_REMOVE,
	];

	public const RESULT_ACTIONS = [
		'edit' => Access\ActionDictionary::ACTION_RESULT_EDIT,
		'remove' => Access\ActionDictionary::ACTION_RESULT_REMOVE,
	];

	public const ELAPSED_TIME_ACTIONS = [
		'edit' => Access\ActionDictionary::ACTION_ELAPSED_TIME_UPDATE,
		'remove' => Access\ActionDictionary::ACTION_ELAPSED_TIME_DELETE,
	];

	public const FLOW_ACTIONS = [
		'read' => 'flow_read', /** @see FlowAction */
	];

	public const USER_ACTIONS = [
		'tasks' => [
			'create' => Access\ActionDictionary::ACTION_TASK_CREATE,
			'createFromTemplate' => Access\ActionDictionary::ACTION_TASK_CREATE,
			'robot' => Access\ActionDictionary::ACTION_TASK_ROBOT_EDIT,
			'admin' => Access\ActionDictionary::ACTION_TASK_ADMIN,
		],
		'template' => [
			'create' => Access\ActionDictionary::ACTION_TEMPLATE_CREATE,
		],
		'flow' => [
			'create' => FlowAction::CREATE,
		],
	];

	public const TEMPLATE_ACTIONS = [
		'read' => Access\ActionDictionary::ACTION_TEMPLATE_READ,
		'edit' => Access\ActionDictionary::ACTION_TEMPLATE_EDIT,
		'remove' => Access\ActionDictionary::ACTION_TEMPLATE_REMOVE,
		'create' => Access\ActionDictionary::ACTION_TEMPLATE_CREATE,
		'changeRights' => Access\ActionDictionary::ACTION_TEMPLATE_CHANGE_RIGHTS,
		'detachParent' => Access\ActionDictionary::ACTION_TEMPLATE_DETACH_PARENT,
	];

	public const SUBTEMPLATE_ACTIONS = [
		'edit' => Access\ActionDictionary::ACTION_TEMPLATE_EDIT,
		'detachParent' => Access\ActionDictionary::ACTION_TEMPLATE_DETACH_PARENT,
		'remove' => Access\ActionDictionary::ACTION_TEMPLATE_REMOVE,
	];

	public const RELATED_TASK_TEMPLATE_ACTIONS = [
		'edit' => Access\ActionDictionary::ACTION_TEMPLATE_EDIT,
		'detachRelated' => Access\ActionDictionary::ACTION_TEMPLATE_DETACH_RELATED_TASK,
		'deadline' => Access\ActionDictionary::ACTION_TASK_DEADLINE,
		'detachParent' => Access\ActionDictionary::ACTION_TASK_DETACH_PARENT,
		'delegate' => Access\ActionDictionary::ACTION_TASK_DELEGATE,
		'changeResponsible' => Access\ActionDictionary::ACTION_TASK_CHANGE_RESPONSIBLE,
		'start' => Access\ActionDictionary::ACTION_TASK_START,
		'complete' => Access\ActionDictionary::ACTION_TASK_COMPLETE,
		'defer' => Access\ActionDictionary::ACTION_TASK_DEFER,
		'pause' => Access\ActionDictionary::ACTION_TASK_PAUSE,
		'renew' => Access\ActionDictionary::ACTION_TASK_RENEW,
		'createSubtask' => Access\ActionDictionary::ACTION_TASK_CREATE_SUB_TASK,
		'remove' => Access\ActionDictionary::ACTION_TASK_REMOVE,
	];
}
