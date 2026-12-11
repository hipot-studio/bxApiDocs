<?php

namespace Bitrix\Tasks\GroupAction;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Tasks\Flow\FlowFeature;
use Bitrix\Tasks\Integration\Bitrix24;
use Bitrix\Tasks\Integration\Bitrix24\FeatureDictionary;
use Bitrix\Tasks\Integration\CRM\CrmInTasksFeature;
use Bitrix\Tasks\Integration\Extranet\User;
use Bitrix\Tasks\Util\Restriction\Bitrix24Restriction\Limit\ProjectLimit;

final class ActionRegistry
{
	public const ACTION_PING = 'ping';
	public const ACTION_COMPLETE = 'complete';
	public const ACTION_SET_DEADLINE = 'setdeadline';
	public const ACTION_ADJUST_DEADLINE = 'adjustdeadline';
	public const ACTION_SUBSTRACT_DEADLINE = 'substractdeadline';
	public const ACTION_REMOVE_DEADLINE = 'removedeadline';
	public const ACTION_SET_TASK_CONTROL = 'settaskcontrol';
	public const ACTION_SET_RESPONSIBLE = 'setresponsible';
	public const ACTION_SET_ORIGINATOR = 'setoriginator';
	public const ACTION_ADD_AUDITOR = 'addauditor';
	public const ACTION_ADD_ACCOMPLICE = 'addaccomplice';
	public const ACTION_MUTE = 'mute';
	public const ACTION_UNMUTE = 'unmute';
	public const ACTION_ADD_FAVORITE = 'addtofavorite';
	public const ACTION_REMOVE_FAVORITE = 'removefromfavorite';
	public const ACTION_SET_GROUP = 'setgroup';
	public const ACTION_SET_COLLAB = 'setcollab';
	public const ACTION_SET_FLOW = 'setflow';
	public const ACTION_BIND_CRM = 'bindcrm';
	public const ACTION_ADD_TAG = 'addtag';
	public const ACTION_DELETE = 'delete';

	/**
	 * Kanban only actions: the grid has no stages, so these actions have no menu definitions here.
	 */
	public const ACTION_SET_STAGE = 'setstage';
	public const ACTION_MOVE_AND_DELETE_STAGE = 'moveanddeletestage';

	public const AVAILABILITY_TASK_CONTROL = 'taskControl';
	public const AVAILABILITY_OBSERVERS_PARTICIPANTS = 'observersParticipants';
	public const AVAILABILITY_PROJECT = 'project';
	public const AVAILABILITY_COLLABER = 'collaber';
	public const AVAILABILITY_FLOW = 'flow';
	public const AVAILABILITY_CRM = 'crm';
	public const AVAILABILITY_CRM_MODULE = 'crmModule';

	private const AVAILABILITY_KEYS = [
		self::AVAILABILITY_TASK_CONTROL,
		self::AVAILABILITY_OBSERVERS_PARTICIPANTS,
		self::AVAILABILITY_PROJECT,
		self::AVAILABILITY_COLLABER,
		self::AVAILABILITY_FLOW,
		self::AVAILABILITY_CRM,
		self::AVAILABILITY_CRM_MODULE,
	];

	private array $availability;

	/**
	 * Creates the registry with runtime or explicitly supplied availability.
	 *
	 * @param array<string, bool>|null $availability
	 */
	public function __construct(?array $availability = null)
	{
		$this->availability = $availability ?? $this->resolveAvailability();
		$this->availability += array_fill_keys(self::AVAILABILITY_KEYS, false);
	}

	/**
	 * Returns the available group action definitions.
	 *
	 * @return array<int, array{id: string, messageKey: string, parameters: array}>
	 */
	public function getAvailableActions(): array
	{
		return array_values(
			array_filter(
				$this->getDefinitions(),
				fn(array $action): bool => $this->isAvailable($action['id']),
			),
		);
	}

	private function resolveAvailability(): array
	{
		$isCollaber = User::isCollaber((int)CurrentUser::get()->getId());
		$projectEnabled = ProjectLimit::isFeatureEnabledOrTrial();
		$flowEnabled = $projectEnabled && !$isCollaber && FlowFeature::isOn();
		$crmEnabled = CrmInTasksFeature::isOn();

		return [
			self::AVAILABILITY_TASK_CONTROL => Bitrix24::checkFeatureEnabled(
				FeatureDictionary::TASK_CONTROL,
			),
			self::AVAILABILITY_OBSERVERS_PARTICIPANTS => Bitrix24::checkFeatureEnabled(
				FeatureDictionary::TASK_OBSERVERS_PARTICIPANTS,
			),
			self::AVAILABILITY_PROJECT => $projectEnabled,
			self::AVAILABILITY_COLLABER => $isCollaber,
			self::AVAILABILITY_FLOW => $flowEnabled,
			self::AVAILABILITY_CRM => $crmEnabled,
			self::AVAILABILITY_CRM_MODULE => $crmEnabled && Loader::includeModule('crm'),
		];
	}

	private function isAvailable(string $actionId): bool
	{
		return match ($actionId)
		{
			self::ACTION_SET_TASK_CONTROL => $this->availability[self::AVAILABILITY_TASK_CONTROL],
			self::ACTION_ADD_AUDITOR,
			self::ACTION_ADD_ACCOMPLICE => $this->availability[self::AVAILABILITY_OBSERVERS_PARTICIPANTS],
			self::ACTION_SET_GROUP =>
				$this->availability[self::AVAILABILITY_PROJECT]
				&& !$this->availability[self::AVAILABILITY_COLLABER],
			self::ACTION_SET_COLLAB =>
				$this->availability[self::AVAILABILITY_PROJECT]
				&& $this->availability[self::AVAILABILITY_COLLABER],
			self::ACTION_SET_FLOW =>
				$this->availability[self::AVAILABILITY_PROJECT]
				&& $this->availability[self::AVAILABILITY_FLOW]
				&& !$this->availability[self::AVAILABILITY_COLLABER],
			self::ACTION_BIND_CRM =>
				$this->availability[self::AVAILABILITY_CRM]
				&& $this->availability[self::AVAILABILITY_CRM_MODULE],
			default => true,
		};
	}

	/**
	 * @return array<int, array{id: string, messageKey: string, parameters: array}>
	 */
	private function getDefinitions(): array
	{
		$deadlineShiftParameters = [
			[
				'name' => 'num',
				'type' => 'number',
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_VALUE',
			],
			[
				'name' => 'type',
				'type' => 'select',
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_UNIT',
				'options' => [
					[
						'value' => 'day',
						'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_AT_DAY',
					],
					[
						'value' => 'week',
						'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_AT_WEEK_MSGVER_1',
					],
					[
						'value' => 'month',
						'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_AT_MONTH',
					],
				],
			],
		];

		return [
			[
				'id' => self::ACTION_PING,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_PING',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_COMPLETE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_COMPLETE',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_SET_DEADLINE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_DEADLINE',
				'parameters' => [
					[
						'name' => 'setDeadline',
						'type' => 'date',
					],
				],
			],
			[
				'id' => self::ACTION_ADJUST_DEADLINE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_RIGHT',
				'parameters' => $deadlineShiftParameters,
			],
			[
				'id' => self::ACTION_SUBSTRACT_DEADLINE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_MOVE_DEADLINE_LEFT',
				'parameters' => $deadlineShiftParameters,
			],
			[
				'id' => self::ACTION_REMOVE_DEADLINE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_REMOVE_DEADLINE',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_SET_TASK_CONTROL,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_TASK_CONTROL_V2_MSGVER_1',
				'parameters' => [
					[
						'name' => 'taskControlState',
						'type' => 'select',
						'options' => [
							[
								'value' => 'Y',
								'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_TASK_CONTROL_YES',
							],
							[
								'value' => 'N',
								'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_TASK_CONTROL_NO',
							],
						],
					],
				],
			],
			[
				'id' => self::ACTION_SET_RESPONSIBLE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_CHANGE_ASSIGNEE',
				'parameters' => [
					[
						'name' => 'responsibleId',
						'type' => 'user',
					],
				],
			],
			[
				'id' => self::ACTION_SET_ORIGINATOR,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_CHANGE_ORIGINATOR',
				'parameters' => [
					[
						'name' => 'originatorId',
						'type' => 'user',
					],
				],
			],
			[
				'id' => self::ACTION_ADD_AUDITOR,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_ADD_AUDITOR',
				'parameters' => [
					[
						'name' => 'auditorId',
						'type' => 'user',
					],
				],
			],
			[
				'id' => self::ACTION_ADD_ACCOMPLICE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_ADD_ACCOMPLICE',
				'parameters' => [
					[
						'name' => 'accompliceId',
						'type' => 'user',
					],
				],
			],
			[
				'id' => self::ACTION_MUTE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_MUTE',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_UNMUTE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_UNMUTE',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_ADD_FAVORITE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_ADD_FAVORITE',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_REMOVE_FAVORITE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_DELETE_FAVORITE',
				'parameters' => [],
			],
			[
				'id' => self::ACTION_SET_GROUP,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_GROUP',
				'parameters' => [
					[
						'name' => 'specifyGroupId',
						'type' => 'group',
					],
				],
			],
			[
				'id' => self::ACTION_SET_COLLAB,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_COLLAB',
				'parameters' => [
					[
						'name' => 'specifyGroupId',
						'type' => 'group',
					],
				],
			],
			[
				'id' => self::ACTION_SET_FLOW,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_SET_FLOW',
				'parameters' => [
					[
						'name' => 'flowId',
						'type' => 'flow',
					],
				],
			],
			[
				'id' => self::ACTION_BIND_CRM,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_BIND_CRM',
				'parameters' => [
					[
						'name' => 'crmItemId',
						'type' => 'crm',
					],
				],
			],
			[
				'id' => self::ACTION_ADD_TAG,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_ADD_TAG',
				'parameters' => [
					[
						'name' => 'tagName',
						'type' => 'tag',
					],
				],
			],
			[
				'id' => self::ACTION_DELETE,
				'messageKey' => 'TASKS_LIST_GROUP_ACTION_REMOVE',
				'parameters' => [],
			],
		];
	}
}
