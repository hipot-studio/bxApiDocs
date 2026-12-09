<?php

use Bitrix\Main;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

if (!\Bitrix\Main\Loader::includeModule('bizproc'))
{
	return;
}

class BizprocWorkflowFaces extends \CBitrixComponent
{

	protected $workflowId;

	protected function getWorkflowId()
	{
		if ($this->workflowId === null)
		{
			$this->workflowId = !empty($this->arParams['WORKFLOW_ID']) ? preg_replace('#[^A-Z0-9\.]#i', '', $this->arParams['WORKFLOW_ID']) : 0;
		}
		return $this->workflowId;
	}

	protected function getTargetTaskId()
	{
		return isset($this->arParams['TARGET_TASK_ID']) ? (int)$this->arParams['TARGET_TASK_ID'] : 0;
	}

	protected function getStartedBy($workflowState)
	{
		if ($workflowState['STARTED_BY'])
		{
			$iterator = CUser::GetList("id", "asc",
				array('ID' => $workflowState['STARTED_BY']),
				array('FIELDS' => array('ID', 'PERSONAL_PHOTO', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'TITLE'))
			);
			$startedUser = $iterator->fetch();
			if ($startedUser)
				return $startedUser;
		}
		return false;
	}

	protected function getWorkflowStateInfo()
	{
		if (!empty($this->arParams['~WORKFLOW_STATE_INFO']) && is_array($this->arParams['~WORKFLOW_STATE_INFO']))
			return $this->arParams['~WORKFLOW_STATE_INFO'];
		return \CBPStateService::getWorkflowStateInfo($this->getWorkflowId());
	}

	protected function rebuildTaskList(&$tasks, $taskId)
	{
		$target = null;
		$historyMode = false;
		while ($task = array_shift($tasks['RUNNING']))
		{
			if ($task['ID'] == $taskId)
			{
				$target = $task;
				break;
			}
		}
		if (!$target)
		{
			while ($task = array_shift($tasks['COMPLETED']))
			{
				if ($task['ID'] == $taskId)
				{
					$target = $task;
					break;
				}
				else
					$historyMode = true;
			}
		}
		if ($target)
		{
			$tasks['RUNNING'] = array($target);
		}

		$tasks['COMPLETED_CNT'] = sizeof($tasks['COMPLETED']);
		$tasks['RUNNING_CNT'] = sizeof($tasks['RUNNING']);
		$tasks['RUNNING_ALL_USERS'] = isset($tasks['RUNNING'][0]) ? $tasks['RUNNING'][0]['USERS'] : array();
		$tasks['IS_HISTORY'] = $historyMode;
	}

	public function executeComponent()
	{
		if ($this->getWorkflowId())
		{
			$workflowState = $this->getWorkflowStateInfo();
			$tasks = CBPViewHelper::getWorkflowTasks($workflowState['ID'], true, true);
			$lastUserStatus = CBPTaskUserStatus::Ok;
			if (isset($tasks['COMPLETED'][0]['USERS'][0]['STATUS']))
				$lastUserStatus = $tasks['COMPLETED'][0]['USERS'][0]['STATUS'];

			if ($this->getTargetTaskId())
				$this->rebuildTaskList($tasks, $this->getTargetTaskId());

			$this->arResult = array(
				'WORKFLOW_ID' => $this->getWorkflowId(),
				'STATE_TITLE' => $workflowState['WORKFLOW_STATUS'] === null && empty($tasks['IS_HISTORY'])? $workflowState['STATE_TITLE'] : '',
				'TASKS' => $tasks,
				'STARTED_BY' => $this->getStartedBy($workflowState),
				'DOCUMENT_ID' => $workflowState['DOCUMENT_ID'],
				'LAST_USER_STATUS' => $lastUserStatus,
			);
		}

		if (
			isset($this->arParams['SITE_TEMPLATE_ID'])
			&& $this->arParams['SITE_TEMPLATE_ID'] <> ''
		)
		{
			$this->setSiteTemplateId($this->arParams['SITE_TEMPLATE_ID']);
		}

		if ($this->isAirDesign())
		{
			if (!empty($this->arResult['WORKFLOW_ID']))
			{
				$this->arResult['AIR_DATA'] = $this->prepareAirData();
			}

			$this->includeComponentTemplate('air');

			return;
		}

		$this->includeComponentTemplate();
	}

	public function isAirDesign(): bool
	{
		return ($this->arParams['AIR_DESIGN'] ?? '') === 'Y';
	}

	public function prepareAirData(): array
	{
		Main\Localization\Loc::loadMessages(__DIR__ . '/templates/.default/template.php');

		$author = !empty($this->arResult['STARTED_BY']) && is_array($this->arResult['STARTED_BY'])
			? $this->prepareAirAuthor($this->arResult['STARTED_BY'])
			: null
		;
		$lastUserStatus = (int)($this->arResult['LAST_USER_STATUS'] ?? 0);
		$tasks = $this->arResult['TASKS'] ?? [];

		return [
			'workflowId' => (string)$this->arResult['WORKFLOW_ID'],
			'stateTitle' => (string)($this->arResult['STATE_TITLE'] ?? ''),
			'finishedReady' => $lastUserStatus === CBPTaskUserStatus::Yes || $lastUserStatus === CBPTaskUserStatus::Ok,
			'author' => $author,
			'documentType' => $author === null ? $this->getAirDocumentType() : null,
			'completed' => $this->prepareAirCompleted($tasks),
			'running' => $this->prepareAirRunning($tasks),
		];
	}

	private function prepareAirAuthor(array $user): array
	{
		return [
			'id' => (int)$user['ID'],
			'name' => (string)CBPViewHelper::getUserFullName($user),
			'photo' => $this->encodeAirPhoto((string)CBPViewHelper::getUserPhotoSrc($user)),
			'status' => CBPTaskUserStatus::Waiting,
		];
	}

	private function getAirDocumentType(): string
	{
		$entity = $this->arResult['DOCUMENT_ID'][0] ?? null;

		return in_array($entity, ['crm', 'disk', 'lists', 'tasks'], true) ? $entity : 'other';
	}

	private function prepareAirCompleted(array $tasks): ?array
	{
		if (empty($tasks['COMPLETED'][0]))
		{
			return null;
		}

		$task = $tasks['COMPLETED'][0];
		$completedCount = (int)($tasks['COMPLETED_CNT'] ?? 0);
		$usersCount = (int)($task['USERS_CNT'] ?? 0);

		$collapsed = $tasks['COMPLETED'];
		array_shift($collapsed);

		return [
			'name' => (string)($task['~NAME'] ?? $task['NAME'] ?? ''),
			'user' => $this->prepareAirUser($task['USERS'][0] ?? null),
			'moreText' => $completedCount >= 2 ? $this->getAirMessage('BPWLFC_MORE_1', $completedCount - 1) : '',
			'morePopup' => $completedCount >= 2 ? self::prepareTasksForJs($collapsed) : null,
			'totalText' => $usersCount > 1 ? $this->getAirMessage('BPWLFC_TOTAL_1', $usersCount) : '',
			'totalPopup' => $usersCount > 1 ? self::prepareTasksForJs([$task]) : null,
		];
	}

	private function prepareAirRunning(array $tasks): ?array
	{
		if (empty($tasks['RUNNING'][0]))
		{
			return null;
		}

		$allUsers = $tasks['RUNNING_ALL_USERS'] ?? [];
		$allCount = count($allUsers);

		return [
			'user' => $this->prepareAirUser(
				$this->findCurrentUser($allUsers) ?? $tasks['RUNNING'][0]['USERS'][0] ?? null
			),
			'totalText' => $allCount >= 2 ? $this->getAirMessage('BPWLFC_TOTAL_1', $allCount) : '',
			'totalPopup' => $allCount >= 2 ? self::prepareTasksForJs($tasks['RUNNING']) : null,
		];
	}

	private function findCurrentUser(array $users): ?array
	{
		$currentUserId = (int)Main\Engine\CurrentUser::get()->getId();
		if ($currentUserId <= 0 || count($users) < 2)
		{
			return null;
		}

		foreach ($users as $user)
		{
			if ((int)$user['USER_ID'] === $currentUserId)
			{
				return $user;
			}
		}

		return null;
	}

	private function prepareAirUser(?array $user): array
	{
		return [
			'id' => (int)($user['USER_ID'] ?? 0),
			'name' => (string)($user['FULL_NAME'] ?? ''),
			'photo' => $this->encodeAirPhoto((string)($user['PHOTO_SRC'] ?? '')),
			'status' => (int)($user['STATUS'] ?? CBPTaskUserStatus::Waiting),
		];
	}

	private function encodeAirPhoto(string $src): string
	{
		return $src !== '' ? Main\Web\Uri::urnEncode($src) : '';
	}

	private function getAirMessage(string $code, int $count): string
	{
		return (string)Main\Localization\Loc::getMessage($code, ['#N#' => $count]);
	}

	public static function prepareTasksForJs($tasks)
	{
		$result = array();
		foreach ($tasks as $task)
		{
			$t = array(
				'ID' => $task['ID'],
				'NAME' => $task['NAME'],
				'USERS' => array()
			);
			foreach ($task['USERS'] as $user)
			{
				$t['USERS'][] = array(
					'USER_ID' => $user['USER_ID'],
					'STATUS' => $user['STATUS'],
					'FULL_NAME' => htmlspecialcharsbx($user['FULL_NAME']),
					'PHOTO_SRC' => htmlspecialcharsbx($user['PHOTO_SRC']),
				);
			}
			$result[] = $t;
		}
		return $result;
	}
}