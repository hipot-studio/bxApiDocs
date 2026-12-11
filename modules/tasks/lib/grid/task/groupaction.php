<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Grid\Task;

use Bitrix\Main\Grid\Panel\Actions;
use Bitrix\Main\Grid\Panel\Snippet;
use Bitrix\Main\Grid\Panel\Types;
use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\GroupAction\ActionRegistry;

Loc::loadMessages(__FILE__);

class GroupAction
{
	public const ACTION_NONE = 'none';
	public const ACTION_PING = ActionRegistry::ACTION_PING;
	public const ACTION_COMPLETE = ActionRegistry::ACTION_COMPLETE;
	public const ACTION_SET_DEADLINE = ActionRegistry::ACTION_SET_DEADLINE;
	public const ACTION_ADJUST_DEADLINE = ActionRegistry::ACTION_ADJUST_DEADLINE;
	public const ACTION_SUBSTRACT_DEADLINE = ActionRegistry::ACTION_SUBSTRACT_DEADLINE;
	public const ACTION_REMOVE_DEADLINE = ActionRegistry::ACTION_REMOVE_DEADLINE;
	public const ACTION_SET_TASK_CONTROL = ActionRegistry::ACTION_SET_TASK_CONTROL;
	public const ACTION_SET_RESPONSIBLE = ActionRegistry::ACTION_SET_RESPONSIBLE;
	public const ACTION_SET_ORIGINATOR = ActionRegistry::ACTION_SET_ORIGINATOR;
	public const ACTION_ADD_AUDITOR = ActionRegistry::ACTION_ADD_AUDITOR;
	public const ACTION_ADD_ACCOMPLICE = ActionRegistry::ACTION_ADD_ACCOMPLICE;
	public const ACTION_MUTE = ActionRegistry::ACTION_MUTE;
	public const ACTION_UNMUTE = ActionRegistry::ACTION_UNMUTE;
	public const ACTION_ADD_FAVORITE = ActionRegistry::ACTION_ADD_FAVORITE;
	public const ACTION_REMOVE_FAVORITE = ActionRegistry::ACTION_REMOVE_FAVORITE;
	public const ACTION_SET_GROUP = ActionRegistry::ACTION_SET_GROUP;
	public const ACTION_SET_COLLAB = ActionRegistry::ACTION_SET_COLLAB;
	public const ACTION_SET_FLOW = ActionRegistry::ACTION_SET_FLOW;
	public const ACTION_BIND_CRM = ActionRegistry::ACTION_BIND_CRM;
	public const ACTION_ADD_TAG = ActionRegistry::ACTION_ADD_TAG;
	public const ACTION_DELETE = ActionRegistry::ACTION_DELETE;

	private ActionRegistry $actionRegistry;

	public function __construct(?ActionRegistry $actionRegistry = null)
	{
		$this->actionRegistry = $actionRegistry ?? new ActionRegistry();
	}

	public function prepareGroupActions($gridId, array $disabledActions = []): array
	{
		$snippet = new Snippet();

		return [
			'GROUPS' => [
				[
					'ITEMS' => [
						[
							'ID' => "action_button_{$gridId}",
							'NAME' => "action_button_{$gridId}",
							'TYPE' => Types::DROPDOWN,
							'ITEMS' => $this->getActionList($disabledActions),
						],
						$snippet->getApplyButton([
							'ONCHANGE' => [
								[
									'ACTION' => Actions::CALLBACK,
									'DATA' => [
										['JS' => "BX.Tasks.GridActions.confirmGroupAction('{$gridId}')"],
									],
								],
							],
						]),
						$snippet->getForAllCheckbox(),
					],
				],
			],
		];
	}

	private function getActionList(array $disabled = []): array
	{
		$list = $this->getFullList();
		if (empty($disabled))
		{
			return $list;
		}

		foreach ($list as $key => $row)
		{
			if (in_array($row['VALUE'], $disabled))
			{
				unset($list[$key]);
			}
		}

		return $list;
	}

	private function getFullList(): array
	{
		$actionList = [$this->getNoneAction()];

		foreach ($this->actionRegistry->getAvailableActions() as $action)
		{
			$actionList[] = $this->prepareAction($action);
		}

		return $actionList;
	}

	private function getNoneAction(): array
	{
		return [
			'NAME' => Loc::getMessage('TASKS_LIST_CHOOSE_ACTION'),
			'VALUE' => self::ACTION_NONE,
			'ONCHANGE' => [
				[
					'ACTION' => Actions::CALLBACK,
					'DATA' => [
						['JS' => 'BX.Tasks.GridActions.setCurrentGroupAction(null)'],
					],
				],
			],
		];
	}

	private function prepareAction(array $action): array
	{
		return [
			'NAME' => Loc::getMessage($action['messageKey']),
			'VALUE' => $action['id'],
			'ONCHANGE' => $this->getActionOnChange($action),
		];
	}

	private function getActionOnChange(array $action): array
	{
		return match ($action['id'])
		{
			ActionRegistry::ACTION_PING,
			ActionRegistry::ACTION_COMPLETE,
			ActionRegistry::ACTION_MUTE,
			ActionRegistry::ACTION_UNMUTE,
			ActionRegistry::ACTION_ADD_FAVORITE,
			ActionRegistry::ACTION_REMOVE_FAVORITE,
			ActionRegistry::ACTION_REMOVE_DEADLINE,
			ActionRegistry::ACTION_DELETE => $this->getSimpleActionConfig($action['id']),
			ActionRegistry::ACTION_SET_DEADLINE => $this->getSetDeadlineConfig(),
			ActionRegistry::ACTION_ADJUST_DEADLINE,
			ActionRegistry::ACTION_SUBSTRACT_DEADLINE => $this->getMoveDeadlineConfig($action['parameters']),
			ActionRegistry::ACTION_SET_TASK_CONTROL => $this->getTaskControlConfig($action['parameters']),
			ActionRegistry::ACTION_SET_RESPONSIBLE => $this->getUserConfig('responsible'),
			ActionRegistry::ACTION_SET_ORIGINATOR => $this->getUserConfig('originator'),
			ActionRegistry::ACTION_ADD_AUDITOR => $this->getUserConfig('auditor'),
			ActionRegistry::ACTION_ADD_ACCOMPLICE => $this->getUserConfig('accomplice'),
			ActionRegistry::ACTION_SET_GROUP,
			ActionRegistry::ACTION_SET_COLLAB => $this->getGroupConfig($action['id']),
			ActionRegistry::ACTION_SET_FLOW => $this->getFlowConfig(),
			ActionRegistry::ACTION_BIND_CRM => $this->getCrmConfig(),
			ActionRegistry::ACTION_ADD_TAG => $this->getTagConfig(),
			default => [],
		};
	}

	private function getSimpleActionConfig(string $actionId): array
	{
		return [
			['ACTION' => Actions::RESET_CONTROLS],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('{$actionId}')"],
				],
			],
		];
	}

	private function getSetDeadlineConfig(): array
	{
		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::DATE,
						'ID' => 'action_set_deadline',
						'NAME' => 'ACTION_SET_DEADLINE',
						'VALUE' => '',
						'TIME' => true,
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('setdeadline')"],
				],
			],
		];
	}

	private function getMoveDeadlineConfig(array $parameters): array
	{
		$type = $this->getParameter($parameters, 'type');

		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::TEXT,
						'ID' => 'action_move_deadline_num',
						'NAME' => 'num',
						'VALUE' => '',
					],
					[
						'TYPE' => Types::DROPDOWN,
						'ID' => 'action_move_deadline_type',
						'NAME' => 'type',
						'ITEMS' => $this->prepareOptions($type),
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('changedeadline')"],
				],
			],
		];
	}

	private function getTaskControlConfig(array $parameters): array
	{
		$taskControlState = $this->getParameter($parameters, 'taskControlState');

		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::DROPDOWN,
						'ID' => 'action_set_task_control',
						'NAME' => 'value',
						'ITEMS' => $this->prepareOptions($taskControlState),
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('settaskcontrol')"],
				],
			],
		];
	}

	private function getUserConfig(string $key): array
	{
		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::TEXT,
						'ID' => "action_set_{$key}_text",
						'NAME' => "{$key}Text",
						'VALUE' => '',
						'SIZE' => 1,
					],
					[
						'TYPE' => Types::HIDDEN,
						'ID' => "action_set_{$key}",
						'NAME' => "{$key}Id",
						'VALUE' => '',
						'SIZE' => 1,
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.initPopupBalloon('user','action_set_{$key}_text','action_set_{$key}');"],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('changeuser')"],
				],
			],
		];
	}

	private function getGroupConfig(string $actionId): array
	{
		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::TEXT,
						'ID' => 'action_set_group_search',
						'NAME' => 'ACTION_SET_GROUP_SEARCH',
					],
					[
						'TYPE' => Types::HIDDEN,
						'ID' => 'action_set_group_id',
						'NAME' => 'groupId',
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.initPopupBalloon('group','action_set_group_search','action_set_group_id');"],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('{$actionId}')"],
				],
			],
		];
	}

	private function getFlowConfig(): array
	{
		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::TEXT,
						'ID' => 'action_set_flow_search',
						'NAME' => 'ACTION_SET_FLOW_SEARCH',
					],
					[
						'TYPE' => Types::HIDDEN,
						'ID' => 'action_set_flow_id',
						'NAME' => 'flowId',
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.initPopupBalloon('flow','action_set_flow_search','action_set_flow_id');"],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('setflow')"],
				],
			],
		];
	}

	private function getCrmConfig(): array
	{
		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::TEXT,
						'ID' => 'action_bind_crm_search',
						'NAME' => 'ACTION_BIND_CRM_SEARCH',
					],
					[
						'TYPE' => Types::HIDDEN,
						'ID' => 'action_bind_crm_id',
						'NAME' => 'crmItemId',
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.initPopupBalloon('crm','action_bind_crm_search','action_bind_crm_id');"],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('bindcrm')"],
				],
			],
		];
	}

	private function getTagConfig(): array
	{
		return [
			[
				'ACTION' => Actions::CREATE,
				'DATA' => [
					[
						'TYPE' => Types::TEXT,
						'ID' => 'action_add_tag_search',
						'NAME' => 'ACTION_ADD_TAG_SEARCH',
					],
					[
						'TYPE' => Types::HIDDEN,
						'ID' => 'action_add_tag_name',
						'NAME' => 'ACTION_ADD_TAG_NAME',
					],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.initPopupBalloon('tag','action_add_tag_search','action_add_tag_name');"],
				],
			],
			[
				'ACTION' => Actions::CALLBACK,
				'DATA' => [
					['JS' => "BX.Tasks.GridActions.setCurrentGroupAction('addtag')"],
				],
			],
		];
	}

	private function getParameter(array $parameters, string $name): array
	{
		foreach ($parameters as $parameter)
		{
			if ($parameter['name'] === $name)
			{
				return $parameter;
			}
		}

		return [];
	}

	private function prepareOptions(array $parameter): array
	{
		return array_map(
			static fn(array $option): array => [
				'NAME' => Loc::getMessage($option['messageKey']),
				'VALUE' => $option['value'],
			],
			$parameter['options'] ?? [],
		);
	}
}
