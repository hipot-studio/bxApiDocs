<?php

namespace Bitrix\Tasks\Integration\Bizproc\Document;

use Bitrix\Bizproc\Public\Service\TestRun\TestRunService;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\UserTable;
use Bitrix\Tasks\Access\AccessCacheLoader;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\Flow\FlowRegistry;
use Bitrix\Tasks\Flow\Path\FlowPathMaker;
use Bitrix\Tasks\Integration\Bizproc\Automation\Factory;
use Bitrix\Tasks\Integration\Bizproc\Starter\TasksModuleSettings;
use Bitrix\Tasks\Integration\CRM\UserField as CrmUserField;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Internals\Task\Mark;
use Bitrix\Tasks\Internals\Task\MemberTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Internals\Task\Priority;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Slider\Path\TaskPathMaker;
use Bitrix\Tasks\Util\Restriction\Bitrix24Restriction\Limit\TaskLimit;
use Bitrix\Socialnetwork;
use Bitrix\Tasks\Util\UserField;
use Bitrix\Tasks\V2\FormV2Feature;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity as V2Entity;
use Bitrix\Tasks\V2\Internal\Entity\Analytics;
use Bitrix\Tasks\V2\Internal\Entity\Analytics\AnalyticsData;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service\ResultService;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Public\Command\Task\AddTaskCommand;

if (!Main\Loader::includeModule('bizproc'))
{
	return;
}

Loc::loadMessages(__FILE__);

class Task implements \IBPWorkflowDocument
{
	public static function getDocumentType($documentId)
	{
		return 'TASK';
	}

	public static function getDocumentFieldTypes()
	{
		$result = \CBPHelper::GetDocumentFieldTypes();
		//TODO: append UF`s
		return $result;
	}

	public static function canUserOperateDocument($operation, $userId, $documentId, $arParameters = array())
	{
		$userId = (int) $userId;
		$user = new \CBPWorkflowTemplateUser($userId);

		if ($user->isAdmin())
		{
			return true; //Admin is the Lord of the Automation
		}

		if (\Bitrix\Tasks\Util\User::isExternalUser($userId))
		{
			return false;
		}

		switch ($operation)
		{
			case \CBPCanUserOperateOperation::CreateWorkflow:
			case \CBPCanUserOperateOperation::CreateAutomation:
			{
				//for admins only, already checked
				break;
			}

			case \CBPCanUserOperateOperation::StartWorkflow:
			case \CBPCanUserOperateOperation::ViewWorkflow:
			case \CBPCanUserOperateOperation::ReadDocument:
			{
				$members = MemberTable::getList([
					'filter' => ['=TASK_ID' => $documentId],
					'select' => ['USER_ID'],
				])->fetchAll();

				$members = array_column($members, 'USER_ID');

				return in_array($userId, $members);
			}

			case \CBPCanUserOperateOperation::WriteDocument:
			{
				$creatorId = MemberTable::getList([
					'filter' => ['=TASK_ID' => $documentId, '=TYPE' => 'O'],
					'select' => ['USER_ID'],
				])->fetch()['USER_ID'];

				return (int) $creatorId === (int) $userId;
			}
		}

		return false;
	}

	public static function canUserOperateDocumentType($operation, $userId, $documentType, $arParameters = array())
	{
		$userId = (int) $userId;
		$user = new \CBPWorkflowTemplateUser($userId);

		if ($user->isAdmin())
		{
			return true; //Admin is the Lord of the Automation
		}

		if (\Bitrix\Tasks\Util\User::isExternalUser($userId))
		{
			return false;
		}

		// if ($operation === \CBPCanUserOperateOperation::CreateAutomation)
		{
			if (static::isProjectTask($documentType))
			{
				$projectId = static::resolveProjectId($documentType);

				if ($projectId > 0 && Main\Loader::includeModule('socialnetwork'))
				{
					$activeFeatures = \CSocNetFeatures::GetActiveFeaturesNames(\SONET_ENTITY_GROUP, $projectId);
					if (!is_array($activeFeatures) || !array_key_exists('tasks', $activeFeatures))
					{
						return false;
					}

					return (\CSocNetUserToGroup::GetUserRole($userId, $projectId) === \SONET_ROLES_OWNER);
				}
			}
			elseif (static::isScrumProjectTask($documentType))
			{
				$projectId = static::resolveScrumProjectId($documentType);

				if ($projectId > 0 && Main\Loader::includeModule('socialnetwork'))
				{
					$activeFeatures = \CSocNetFeatures::GetActiveFeaturesNames(\SONET_ENTITY_GROUP, $projectId);
					if (!is_array($activeFeatures) || !array_key_exists('tasks', $activeFeatures))
					{
						return false;
					}

					return (
						\CSocNetUserToGroup::GetUserRole($userId, $projectId) === \SONET_ROLES_OWNER
						|| \CSocNetUserToGroup::GetUserRole($userId, $projectId) === \SONET_ROLES_MODERATOR
					);
				}
			}
			elseif (static::isPlanTask($documentType))
			{
				$ownerId = static::resolvePlanId($documentType);
				return ($ownerId === $userId);
			}
			elseif (static::isPersonalTask($documentType))
			{
				$ownerId = static::resolvePersonId($documentType);
				return ($ownerId === $userId);
			}
		}

		return false;
	}

	public static function getDocumentAdminPage($documentId)
	{
		$res = \CTasks::GetList(
			array(),
			['ID' => (int) $documentId, 'CHECK_PERMISSIONS' => 'N'],
			array('RESPONSIBLE_ID')
		);
		if ($res && ($task = $res->Fetch()))
		{
			return sprintf(
				'/company/personal/user/%d/tasks/task/view/%d/',
				$task['RESPONSIBLE_ID'],
				$documentId
			);
		}

		return null;
	}

	/**
	 * Status code => name map of the STATUS document field. Public so that an activity needing only these
	 * options does not have to build the whole field set.
	 *
	 * @return array<int, string>
	 */
	public static function getStatusOptions(): array
	{
		return [
			Status::PENDING => Loc::getMessage('TASKS_BP_DOCUMENT_STATUS_PENDING_1'),
			Status::IN_PROGRESS => Loc::getMessage('TASKS_BP_DOCUMENT_STATUS_IN_PROGRESS'),
			Status::SUPPOSEDLY_COMPLETED => Loc::getMessage('TASKS_BP_DOCUMENT_STATUS_SUPPOSEDLY_COMPLETED'),
			Status::COMPLETED => Loc::getMessage('TASKS_BP_DOCUMENT_STATUS_COMPLETED'),
			Status::DEFERRED => Loc::getMessage('TASKS_BP_DOCUMENT_STATUS_DEFERRED'),
		];
	}

	public static function getDocumentFields($documentType)
	{
		$fields = [
			'ID' => [
				'Name' => 'ID',
				'Type' => 'int',
			],
			'TITLE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_TITLE'),
				'Type' => 'string',
				'Editable' => true,
			],
			'DESCRIPTION' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_DESCRIPTION'),
				'Type' => 'text',
				'Editable' => true,
			],
			'IS_IMPORTANT' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_IS_IMPORTANT'),
				'Type' => 'bool',
				'Editable' => true,
			],
			'STATUS' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_STATUS'),
				'Type' => 'select',
				//'Editable' => true,
				'Options' => static::getStatusOptions(),
			],
			'RESPONSIBLE_ID' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_ASSIGNEE_ID'),
				'Type' => 'user',
				'Editable' => true,
			],
			'DATE_START' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_DATE_START'),
				'Type' => 'datetime',
			],
			'DURATION_PLAN' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_DURATION_PLAN'),
				'Type' => 'int',
				'Editable' => true,
			],
			'DURATION_FACT' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_DURATION_FACT'),
				'Type' => 'int',
			],
			'TIME_ESTIMATE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_TIME_ESTIMATE'),
				'Type' => 'int',
				'Editable' => true,
			],
			'DEADLINE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_DEADLINE'),
				'Type' => 'datetime',
				'Editable' => true,
			],
			'START_DATE_PLAN' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_START_DATE_PLAN'),
				'Type' => 'datetime',
				'Editable' => true,
			],
			'END_DATE_PLAN' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_END_DATE_PLAN'),
				'Type' => 'datetime',
				'Editable' => true,
			],
			'IS_EXPIRED' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_IS_EXPIRED'),
				'Type' => 'bool',
			],
			'CREATED_BY' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CREATED_BY'),
				'Type' => 'user',
			],
			'CREATED_DATE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CREATED_DATE'),
				'Type' => 'datetime',
			],
			'CHANGED_BY' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CHANGED_BY'),
				'Type' => 'user',
			],
			'CHANGED_DATE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CHANGED_DATE'),
				'Type' => 'datetime',
			],
			'ACTIVITY_DATE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_ACTIVITY_DATE'),
				'Type' => 'datetime',
			],
			'CLOSED_BY' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CLOSED_BY'),
				'Type' => 'user',
			],
			'CLOSED_DATE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CLOSED_DATE'),
				'Type' => 'datetime',
			],
			'MARK' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_MARK_MSGVER_1'),
				'Type' => 'select',
				'Editable' => true,
				'Options' => [
					Mark::POSITIVE => Loc::getMessage('TASKS_BP_DOCUMENT_MARK_POSITIVE'),
					Mark::NEGATIVE => Loc::getMessage('TASKS_BP_DOCUMENT_MARK_NEGATIVE'),
				],
			],
			'ALLOW_CHANGE_DEADLINE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_ALLOW_CHANGE_DEADLINE'),
				'Type' => 'bool',
				'Editable' => true,
			],
			'ALLOW_TIME_TRACKING' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_ALLOW_TIME_TRACKING'),
				'Type' => 'bool',
				'Editable' => true,
			],
			'MATCH_WORK_TIME' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_MATCH_WORK_TIME'),
				'Type' => 'bool',
			],
			'TASK_CONTROL' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_TASK_CONTROL'),
				'Type' => 'bool',
				'Editable' => true,
			],
			'ADD_IN_REPORT' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_ADD_IN_REPORT'),
				'Type' => 'bool',
				//'Editable' => true
			],
			'GROUP_ID' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_GROUP_ID_INT'),
				'Type' => 'int',
				'Editable' => true,
			],
			'GROUP_ID_PRINTABLE' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_GROUP_ID_PRINTABLE'),
				'Type' => 'string',
			],
			'PARENT_ID' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_PARENT_ID'),
				'Type' => 'int',
				'Editable' => true,
			],
			'DEPENDS_ON' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_DEPENDS_ON'),
				'Type' => 'int',
				'Editable' => true,
				'Multiple' => true,
			],
			'ACCOMPLICES' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_ACCOMPLICES'),
				'Type' => 'user',
				'Editable' => true,
				'Multiple' => true,
			],
			'AUDITORS' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_AUDITORS'),
				'Type' => 'user',
				'Editable' => true,
				'Multiple' => true,
			],
			'TAGS' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_TAGS'),
				'Type' => 'string',
				'Editable' => true,
				'Multiple' => true,
			],
			'CHAT_ID' => [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_CHAT_ID_INT'),
				'Type' => 'int',
			],
		];

		$crmField = self::getCrmSystemUserField();
		if ($crmField)
		{
			$fields[$crmField['FIELD_NAME']] = [
				'Name' => ($crmField['EDIT_FORM_LABEL'][LANGUAGE_ID] ?? null)
					?: Loc::getMessage('TASKS_BP_DOCUMENT_CRM_ITEMS'),
				'Type' => $crmField['USER_TYPE_ID'],
				'Editable' => true,
				'Multiple' => \CBPHelper::getBool($crmField['MULTIPLE']),
				'Options' => $crmField['SETTINGS'],
			];
		}

		if (isset($documentType) && (self::isPlanTask($documentType) || self::isPersonalTask($documentType)))
		{
			$fields['MEMBER_ROLE'] = [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_MEMBER_ROLE'),
				'Type' => 'select',
				'Options' => [
					'O' => Loc::getMessage('TASKS_BP_DOCUMENT_MEMBER_ROLE_O'),
					'R' => Loc::getMessage('TASKS_BP_DOCUMENT_MEMBER_ROLE_R_V2'),
					'A' => Loc::getMessage('TASKS_BP_DOCUMENT_MEMBER_ROLE_A'),
					'U' => Loc::getMessage('TASKS_BP_DOCUMENT_MEMBER_ROLE_U'),
				],
			];
		}

		$isV2Form = FormV2Feature::isOn('automation');
		if ($isV2Form || Main\Loader::includeModule('forum'))
		{
			$fields['COMMENT_RESULT'] = [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_COMMENT_RESULT'),
				'Type' => 'text',
				//'Editable' => true,
				'Multiple' => true,
			];
			$fields['COMMENT_RESULT_LAST'] = [
				'Name' => Loc::getMessage('TASKS_BP_DOCUMENT_COMMENT_RESULT_LAST'),
				'Type' => 'text',
				//'Editable => true,
				'Multiple' => false,
			];
		}

		return array_merge($fields, self::getFieldsCreatedByUser());
	}

	public static function getFieldsCreatedByUser(string $type = null)
	{
		static $fieldsCreatedByUser = null;
		if(is_array($fieldsCreatedByUser))
		{
			return isset($type) ? self::filterUserFields($type, $fieldsCreatedByUser) : $fieldsCreatedByUser;
		}
		$fieldsCreatedByUser = [];

		$fieldsCreatedByUserData = \Bitrix\Main\UserFieldTable::getList([
			'select' => [
				'ID',
				'FIELD_NAME',
				'USER_TYPE_ID',
				'EDIT_IN_LIST',
				'MANDATORY',
				'MULTIPLE',
				'EDIT_FORM_LABEL' => 'LABELS.EDIT_FORM_LABEL',
			],
			'filter' => [
				'=ENTITY_ID' => 'TASKS_TASK',
				'!@FIELD_NAME' => UserField::getSystemFields(),
			],
			'runtime' => [
				\Bitrix\Main\UserFieldTable::getLabelsReference('LABELS', LANGUAGE_ID),
			],
		])->fetchAll();

		foreach ($fieldsCreatedByUserData as $field)
		{
			$name = $field['EDIT_FORM_LABEL'] ?: $field['FIELD_NAME'];

			$fieldsCreatedByUser[$field['FIELD_NAME']] = [
				'Name' => $name,
				'Type' => $field['USER_TYPE_ID'] === 'boolean' ? 'bool' : $field['USER_TYPE_ID'],
				'Editable' => \CBPHelper::getBool($field['EDIT_IN_LIST']),
				'Required' => \CBPHelper::getBool($field['MANDATORY']),
				'Multiple' => \CBPHelper::getBool($field['MULTIPLE']),
			];
		}

		return isset($type) ? self::filterUserFields($type, $fieldsCreatedByUser) : $fieldsCreatedByUser;
	}

	protected static function filterUserFields(string $type, array $userFields)
	{
		$filteredFields = [];
		foreach ($userFields as $name => $field)
		{
			if($field['Type'] === $type)
			{
				$filteredFields[$name] = $field;
			}
		}
		return $filteredFields;
	}

	/**
	 * Answers the same as the getDocument() fallback of the document service, but reads by primary key
	 * only: a task exists while its b_tasks row does. Deletion removes the row, and the ZOMBIE flag
	 * never hid a task from CTasks::GetByID(), so it is not part of the answer.
	 */
	public static function isDocumentExists($documentId): bool
	{
		$taskId = (int)$documentId;
		if ($taskId <= 0)
		{
			return false;
		}

		return (bool)TaskTable::query()
			->setSelect(['ID'])
			->where('ID', $taskId)
			->setLimit(1)
			->fetch()
		;
	}

	public static function getDocument($documentId, $documentType = null)
	{
		//$task = \Bitrix\Tasks\Item\Task::getInstance($documentId, 1);
		//$fields = $task->getData();
		$args = func_get_args();
		$select = $args[2] ?? [];

		$select = array_merge(
			...array_map(
				static function($selectField)
				{
					$mapFields = [
						'STATUS' => 'REAL_STATUS',
						'IS_IMPORTANT' => 'PRIORITY',
						'IS_EXPIRED' => ['DEADLINE', 'REAL_STATUS', 'CLOSED_DATE'],
						'GROUP_ID_PRINTABLE' => 'GROUP_ID',
						'MEMBER_ROLE' => ['CREATED_BY', 'RESPONSIBLE_ID', 'ACCOMPLICES', 'AUDITORS'],
					];

					$field = $mapFields[$selectField] ?? $selectField;

					return is_array($field) ? $field : [$field];
				},
				$select
			)
		);


		if (empty($select))
		{
			$res = \CTasks::GetByID($documentId, false);
		}
		else
		{
			$res = \CTasks::GetByID($documentId, false, ['select' => $select]);
		}

		$fields = $res ? $res->fetch() : null;

		if (!$fields)
		{
			return null;
		}

		if ($documentType)
		{
			$memberId = 0;
			if (self::isPlanTask($documentType))
			{
				$memberId = self::resolvePlanId($documentType);
			}
			elseif (self::isPersonalTask($documentType))
			{
				$memberId = self::resolvePersonId($documentType);
			}

			if ($memberId > 0)
			{
				$fields['MEMBER_ROLE'] = self::getMemberRole($memberId, $fields);
			}
		}

		$resultService = Container::getInstance()->get(ResultService::class);

		$resultMap = ['COMMENT_RESULT' => true, 'COMMENT_RESULT_LAST' => true];

		$fields = $resultService->enrichFieldsWithResult($fields, (int)$documentId, $resultMap);

		$fields = self::setFlowMessages($fields);

		static::convertFieldsToDocument($fields);

		return $fields;
	}

	private static function getMemberRole($memberId, array $fields)
	{
		if ($memberId === (int)($fields['CREATED_BY'] ?? null))
		{
			return 'O';
		}

		if ($memberId === (int)($fields['RESPONSIBLE_ID'] ?? null))
		{
			return 'R';
		}

		foreach (($fields['ACCOMPLICES'] ?? []) as $accomplice)
		{
			if ($memberId === (int)$accomplice)
			{
				return 'A';
			}
		}

		foreach (($fields['AUDITORS'] ?? []) as $auditor)
		{
			if ($memberId === (int)$auditor)
			{
				return 'U';
			}
		}

		return null;
	}

	public static function createDocument($parentDocumentId, $arFields)
	{
		throw new NotImplementedException('Currently unavailable.');
	}

	/**
	 * @throws \Exception the task was not added
	 */
	public static function createTestDocument(string $documentType, array $fields, int $createdById): string
	{
		$starter = new V2Entity\User(id: $createdById);
		$result = (new AddTaskCommand(
			task: new V2Entity\Task(
				title: (string)($fields['TITLE'] ?? ''),
				creator: $starter,
				responsible: $starter,
			),
			config: new AddConfig(userId: $createdById),
		))->run();

		if (!$result->isSuccess())
		{
			throw new \Exception((string)$result->getError()?->getMessage());
		}

		return (string)$result->getId();
	}

	public static function getTestRunDeclaration(): ?array
	{
		if (!static::isTestRunDocumentSupported())
		{
			return null;
		}

		return [
			'createFields' => ['TITLE'],
			'documentSelector' => ['entityId' => 'task'],
		];
	}

	protected static function isTestRunDocumentSupported(): bool
	{
		return method_exists(TestRunService::class, 'supportsNewDocumentAutomationSuppression');
	}

	public static function updateDocument($documentId, $fields, $modifiedById = null)
	{
		$whiteFieldsList = [
			//string
			'TITLE',
			'DESCRIPTION',
			'TAGS',

			//int
			'IS_IMPORTANT',
			'GROUP_ID',
			'PARENT_ID',
			'DEPENDS_ON',
			'DURATION_PLAN',
			'TIME_ESTIMATE',
			'MARK',

			//user
			'RESPONSIBLE_ID',
			'ACCOMPLICES',
			'AUDITORS',

			//date|datetime
			'DEADLINE',
			'START_DATE_PLAN',
			'END_DATE_PLAN',

			//bool
			'ALLOW_CHANGE_DEADLINE',
			'ALLOW_TIME_TRACKING',
			//'MATCH_WORK_TIME',
			'TASK_CONTROL',
		];

		$crmField = self::getCrmSystemUserField();
		if ($crmField)
		{
			$whiteFieldsList[] = $crmField['FIELD_NAME'];
		}

		$whiteFieldsList = array_merge($whiteFieldsList, array_keys(self::getFieldsCreatedByUser()));

		return static::updateDocumentFields($documentId, $fields, $modifiedById, $whiteFieldsList);
	}

	public static function updateDocumentStatus($documentId, int $status, $modifiedById = null)
	{
		return static::updateDocumentFields($documentId, ['STATUS' => $status], $modifiedById, ['STATUS']);
	}

	private static function updateDocumentFields($documentId, array $fields, $modifiedById, array $whiteFieldsList)
	{
		$fields = array_intersect_key($fields, array_flip($whiteFieldsList));

		if (array_key_exists('DEPENDS_ON', $fields))
		{
			$fields['DEPENDS_ON'] = array_values(
				array_unique(array_map('intval', (array)$fields['DEPENDS_ON']))
			);
		}

		$crmFieldName = CrmUserField::getMainSysUFCode();
		$hasCrmItems = array_key_exists($crmFieldName, $fields);
		$hasDependencies = array_key_exists('DEPENDS_ON', $fields);
		$actorId = (int)$modifiedById;

		if (($hasCrmItems || $hasDependencies) && $actorId <= 0)
		{
			throw new Main\SystemException(Loc::getMessage('TASKS_BP_DOCUMENT_UPDATE_ERROR'));
		}

		if (
			$hasCrmItems
			&& !static::canChangeCrmItems((array)$fields[$crmFieldName], $actorId, (int)$documentId)
		)
		{
			throw new Main\SystemException(Loc::getMessage('TASKS_BP_DOCUMENT_UPDATE_ERROR'));
		}

		if (
			$hasDependencies
			&& !static::canChangeTaskDependencies($fields['DEPENDS_ON'], $actorId, (int)$documentId)
		)
		{
			throw new Main\SystemException(Loc::getMessage('TASKS_BP_DOCUMENT_UPDATE_ERROR'));
		}

		if (isset($fields['RESPONSIBLE_ID']))
		{
			$fields['RESPONSIBLE_ID'] = \CBPHelper::ExtractUsers(
				$fields['RESPONSIBLE_ID'],
				self::resolveDocumentId($documentId),
				true
			);
		}

		if (isset($fields['ACCOMPLICES']))
		{
			$fields['ACCOMPLICES'] = \CBPHelper::ExtractUsers(
				$fields['ACCOMPLICES'],
				self::resolveDocumentId($documentId)
			);
		}

		if (isset($fields['AUDITORS']))
		{
			$fields['AUDITORS'] = \CBPHelper::ExtractUsers(
				$fields['AUDITORS'],
				self::resolveDocumentId($documentId)
			);
		}

		if (isset($fields['IS_IMPORTANT']))
		{
			$fields['PRIORITY'] = $fields['IS_IMPORTANT'] === 'Y' ? Priority::HIGH : Priority::AVERAGE;
			unset($fields['IS_IMPORTANT']);
		}

		if (is_array($fields['TAGS'] ?? null))
		{
			$preparedTags = [];
			foreach ($fields['TAGS'] as $tag)
			{
				if (is_numeric($tag))
				{
					$preparedTags[] = (string)$tag;
				}
				elseif (is_string($tag))
				{
					$preparedTags[] = $tag;
				}
			}

			$fields['TAGS'] = $preparedTags;
		}
		else
		{
			unset($fields['TAGS']);
		}

		$documentFields = self::getDocumentFields(null);
		foreach ($fields as $fieldsName => $fieldValue)
		{
			$property = $documentFields[$fieldsName] ?? null;
			if (!$property)
			{
				continue;
			}

			if (
				is_array($fieldValue)
				&& !\CBPHelper::getBool($property['Multiple'] ?? false)
				&& in_array($property['Type'] ?? null, ['string', 'text'], true)
			)
			{
				$fieldValue = \CBPHelper::stringify($fieldValue);
				if ($fieldValue === '')
				{
					unset($fields[$fieldsName]);
					continue;
				}

				$fields[$fieldsName] = $fieldValue;
			}

			if($property['Type'] === 'bool')
			{
				$isUf = mb_strpos($fieldsName, 'UF_') === 0;
				$fieldValue = \CBPHelper::getBool($fieldValue);
				$fields[$fieldsName] = $isUf ? (int) $fieldValue : ($fieldValue ? 'Y' : 'N');
			}
		}

		//normalize date fields
		$userDateFields = self::getFieldsCreatedByUser('datetime');
		$allDateFields = array_merge(
			['DEADLINE', 'END_DATE_PLAN', 'START_DATE_PLAN'],
			array_keys($userDateFields)
		);
		foreach ($allDateFields as $dateField)
		{
			if (!isset($fields[$dateField]))
			{
				if (array_key_exists($dateField, $fields))
				{
					$fields[$dateField] = '';
				}

				continue;
			}
			$isMultiple = isset($userDateFields[$dateField]) && $userDateFields[$dateField]['Multiple'];
			$fields[$dateField] = self::convertDateValue($fields[$dateField], $isMultiple);
		}

		if (empty($fields))
		{
			return false;
		}

		$prevOccurAsUserId = \Bitrix\Tasks\Util\User::getOccurAsId();
		if ($modifiedById > 0)
		{
			\Bitrix\Tasks\Util\User::setOccurAsId($modifiedById);
		}

		try
		{
			$task = static::createTaskUpdater();
			$result = $task->Update($documentId, $fields, [
				'CHECK_RIGHTS_ON_FILES' => 'N',
				'AUTHOR_ID' => $modifiedById ?: 1,
				'USER_ID' => $modifiedById ?: 1,
				'SPAWNED_BY_WORKFLOW' => true,
				'ANALYTICS_DATA' => self::getAnalyticsDataForUpdate($fields),
			]);

			if ($result === false)
			{
				throw new Main\SystemException(Loc::getMessage('TASKS_BP_DOCUMENT_UPDATE_ERROR'));
			}

			return $result;
		}
		finally
		{
			\Bitrix\Tasks\Util\User::setOccurAsId($prevOccurAsUserId);
		}
	}

	protected static function createTaskUpdater(): \CTasks
	{
		return new \CTasks();
	}

	protected static function canChangeCrmItems(array $crmItemIds, int $userId, int $taskId): bool
	{
		return Container::getInstance()
			->getCrmAccessService()
			->canChangeCrmItems($crmItemIds, $userId, $taskId)
		;
	}

	/**
	 * The change is counted the way the save writes it (UpdateRelatedTasks): what is added against
	 * the undirected set, what is dropped against the rows of the task itself. A business process
	 * reads DEPENDS_ON on its own side, so a link stored by the other end never reaches this set
	 * and the save never drops it: asking for read access to it would refuse an update that leaves
	 * that link alone. Both halves of the change need read access.
	 *
	 * @param list<int> $dependsOn
	 */
	protected static function canChangeTaskDependencies(array $dependsOn, int $userId, int $taskId): bool
	{
		$repository = Container::getInstance()->getRelatedTaskRepository();

		$current = $repository->getRelatedTaskIds($taskId);
		$owned = $repository->getOwnedRelatedTaskIds($taskId);

		$changed = array_values(
			array_unique(
				array_merge(
					array_diff($dependsOn, $current),
					array_diff($owned, $dependsOn),
				)
			)
		);
		if (empty($changed))
		{
			return true;
		}

		// Batch preload keeps the cost independent of the number of dependencies.
		(new AccessCacheLoader())->preloadForReadAccess($userId, $changed);

		$registry = TaskRegistry::getInstance();
		foreach ($changed as $dependencyId)
		{
			if (
				!$registry->isLoadedAndExists($dependencyId)
				|| !TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_READ, $dependencyId)
			)
			{
				return false;
			}
		}

		return true;
	}

	private static function getCrmSystemUserField(): ?array
	{
		return CrmUserField::getSysUFScheme()[CrmUserField::getMainSysUFCode()] ?? null;
	}

	public static function deleteDocument($documentId)
	{
		$res = \CTasks::GetList([], ['ID' => (int) $documentId, 'CHECK_PERMISSIONS' => 'N'], ['CREATED_BY']);
		if ($res && ($task = $res->Fetch()))
		{
			$prevOccurAsUserId = \Bitrix\Tasks\Util\User::getOccurAsId(); // null or positive integer
			\Bitrix\Tasks\Util\User::setOccurAsId($task['CREATED_BY']);

			$task = new \CTasks();
			$task->delete($documentId, [
				'ANALYTICS_DATA' => new AnalyticsData(
					event: Analytics\Event::TaskDelete,
					category: Analytics\Category::TaskOperations,
					section: Analytics\Section::Tasks,
					subSection: Analytics\SubSection::Automation,
					element: Analytics\Element::Auto,
				),
			]);

			\Bitrix\Tasks\Util\User::setOccurAsId($prevOccurAsUserId);
		}

		return true;
	}

	public static function getEntityName($entity)
	{
		return Loc::getMessage('TASKS_BP_DOCUMENT_ENTITY_NAME');
	}

	public static function resolvePersonalTaskType($userId)
	{
		return 'TASK_USER_'.(int)$userId;
	}

	public static function resolvePersonId($documentType)
	{
		return (int)mb_substr($documentType, mb_strlen('TASK_USER_'));
	}

	public static function isPersonalTask($documentType)
	{
		return (mb_strpos($documentType, 'TASK_USER_') === 0);
	}

	public static function resolvePlanTaskType($userId)
	{
		return 'TASK_PLAN_'.(int)$userId;
	}

	public static function resolvePlanId($documentType)
	{
		return (int)mb_substr($documentType, mb_strlen('TASK_PLAN_'));
	}

	public static function isPlanTask($documentType)
	{
		return (mb_strpos($documentType, 'TASK_PLAN_') === 0);
	}

	public static function resolveProjectTaskType($projectId)
	{
		return 'TASK_PROJECT_'.(int)$projectId;
	}

	public static function resolveScrumProjectTaskType($projectId)
	{
		return 'TASK_SCRUM_PROJECT_'.(int) $projectId;
	}

	public static function resolveProjectId($documentType)
	{
		return (int)mb_substr($documentType, mb_strlen('TASK_PROJECT_'));
	}

	public static function resolveScrumProjectId($documentType)
	{
		return (int)mb_substr($documentType, mb_strlen('TASK_SCRUM_PROJECT_'));
	}

	public static function isBizprocTask($documentType): bool
	{
		return $documentType === 'TASK';
	}

	public static function isProjectTask($documentType)
	{
		return (mb_strpos($documentType, 'TASK_PROJECT_') === 0);
	}

	public static function isScrumProjectTask($documentType)
	{
		return (mb_strpos($documentType, 'TASK_SCRUM_PROJECT_') === 0);
	}

	public static function getDocumentName($documentId)
	{
		$res = \CTasks::GetList([], ['ID' => (int) $documentId, 'CHECK_PERMISSIONS' => 'N'], ['TITLE']);
		if ($res && ($task = $res->Fetch()))
		{
			return \Bitrix\Main\Text\Emoji::decode($task['TITLE']);
		}
		return null;
	}

	public static function createAutomationTarget($documentType, $documentId)
	{
		if (mb_strpos($documentType, 'TASK_') === 0)
		{
			return Factory::createTarget($documentType, $documentId);
		}

		return null;
	}

	public static function resolveDocumentId($taskId)
	{
		return ['tasks', __CLASS__, $taskId];
	}

	public static function resolveDocumentType(): array
	{
		return ['tasks', static::class, self::getDocumentType(null)];
	}

	public static function getAllowableOperations($documentType)
	{
		return [];
	}

	public static function getAllowableUserGroups($documentType)
	{
		if (static::isScrumProjectTask($documentType))
		{
			return [
				'scrum_owner' => Loc::getMessage('TASKS_BP_DOCUMENT_SCRUM_OWNER_ROLE'),
				'scrum_master' => Loc::getMessage('TASKS_BP_DOCUMENT_SCRUM_MASTER_ROLE'),
				'scrum_team' => Loc::getMessage('TASKS_BP_DOCUMENT_SCRUM_TEAM_ROLE'),
			];
		}

		return [];
	}

	public static function getUsersFromUserGroup($group, $documentId)
	{
		if ($group === 'responsible')
		{
			$member = MemberTable::getList([
				'filter' => ['=TASK_ID' => $documentId, '=TYPE' => MemberTable::MEMBER_TYPE_RESPONSIBLE],
				'select' => ['USER_ID'],
			])->fetch();

			return $member ? [$member['USER_ID']] : [];
		}
		elseif (strpos($group, 'scrum_') === 0)
		{
			$projectId = static::getProjectId($documentId);

			if ($projectId && Main\Loader::includeModule('socialnetwork'))
			{
				$workGroup = Socialnetwork\Item\Workgroup::getById($projectId);
				$scrumMaster = (int)$workGroup->getScrumMaster();

				if ($group === 'scrum_master')
				{
					return [$scrumMaster];
				}

				if ($group === 'scrum_owner')
				{
					$owner = Socialnetwork\UserToGroupTable::getList([
						'filter' => [
							'=ROLE' => Socialnetwork\UserToGroupTable::ROLE_OWNER,
							'=GROUP_ID' => $projectId,
						],
						'cache' => [
							'ttl' => 3600,
						],
					])->fetch();

					return $owner ? [$owner['USER_ID']] : [];
				}

				//else ($group === 'scrum_team')
				$teamRows = Socialnetwork\UserToGroupTable::getList([
					'filter' => [
						'=ROLE' => Socialnetwork\UserToGroupTable::ROLE_MODERATOR,
						'=GROUP_ID' => $projectId,
					],
					'cache' => [
						'ttl' => 3600,
					],
				])->fetchAll();

				$team = array_column($teamRows, 'USER_ID');
				$team = array_map(fn($user) => (int)$user, $team);

				return array_filter($team, fn($user) => $user !== $scrumMaster);
			}
		}

		return [];
	}

	private static function getProjectId(int $documentId): int
	{
		$document = static::getDocument($documentId);
		if ($document && $document['GROUP_ID'])
		{
			return (int)$document['GROUP_ID'];
		}

		return 0;
	}

	public static function convertFieldsToDocument(array &$fields, array $required = []): void
	{
		$fields['IS_IMPORTANT'] = (($fields['PRIORITY'] ?? null) > Priority::AVERAGE) ? 'Y' : 'N';

		$documentFields = self::getDocumentFields(null);
		foreach ($fields as $fieldName => $fieldValue)
		{
			if(($documentFields[$fieldName]['Type'] ?? null) === 'bool')
			{
				$fields[$fieldName] = self::resolveBoolType($fieldValue);
			}
		}

		//users
		foreach (['RESPONSIBLE_ID', 'CREATED_BY', 'CHANGED_BY', 'CLOSED_BY'] as $userKey)
		{
			$fields[$userKey] = ($fields[$userKey] ?? null) > 0 ?sprintf('user_%d', $fields[$userKey]) : null;
		}
		foreach (($fields['ACCOMPLICES'] ?? []) as $i => $userId)
		{
			$fields['ACCOMPLICES'][$i] = sprintf('user_%d', $userId);
		}
		foreach (($fields['AUDITORS'] ?? []) as $i => $userId)
		{
			$fields['AUDITORS'][$i] = sprintf('user_%d', $userId);
		}
		//$fields['TAGS'] - nothing to do.

		$fields['STATUS'] = $fields['REAL_STATUS'] ?? null;
		$fields['IS_EXPIRED'] = 'N';
		if (!empty($fields['DEADLINE']))
		{
			$closedDateTs = time();
			if ($fields['STATUS'] >= Status::SUPPOSEDLY_COMPLETED && !empty($fields['CLOSED_DATE']))
			{
				$closedDateTs = DateTime::createFromUserTime($fields['CLOSED_DATE'])->getTimestamp();
			}

			$deadlineTs = DateTime::createFromUserTime($fields['DEADLINE'])->getTimestamp();
			if ($deadlineTs <= $closedDateTs)
			{
				$fields['IS_EXPIRED'] = 'Y';
			}
		}

		$fields['GROUP_ID_PRINTABLE'] = Loc::getMessage('TASKS_BP_DOCUMENT_GROUP_ID_PRINTABLE_DEFAULT');
		if ((($fields['GROUP_ID'] ?? null) > 0) && (isset($required['GROUP_ID_PRINTABLE']) || empty($required)))
		{
			$fields['GROUP_ID_PRINTABLE'] = $fields['GROUP_ID'];
			if (Main\Loader::includeModule('socialnetwork'))
			{
				$res = \Bitrix\Socialnetwork\WorkgroupTable::getList(
					['filter' => ['=ID' => $fields['GROUP_ID']], 'select' => ['NAME']]
				);
				if ($row = $res->fetch())
				{
					$fields['GROUP_ID_PRINTABLE'] = $row['NAME'];
				}
			}
		}
		elseif (!isset($required['GROUP_ID']) || (($fields['GROUP_ID'] ?? null) <= 0))
		{
			$fields['GROUP_ID'] = null;
		}

		if ((isset($fields['FLOW_ID']) && $fields['FLOW_ID'] > 0) && (isset($required['FLOW_OWNER']) || empty($required)))
		{
			$flowOwnerId = FlowRegistry::getInstance()->get($fields['FLOW_ID'])->getOwnerId();
			$fields['FLOW_OWNER'] =  'user_' . $flowOwnerId;
		}

		if ((int)($fields['PARENT_ID'] ?? null) <= 0) // issue: 0155930
		{
			$fields['PARENT_ID'] = null;
		}

		if (isset($fields['COMMENT_RESULT']) && (is_array($fields['COMMENT_RESULT'])))
		{
			$results = [];
			/** @var \Bitrix\Tasks\Internals\Task\Result\Result $result */
			foreach ($fields['COMMENT_RESULT'] as $result)
			{
				$results[] = self::prepareText($result->getText()); //$result->getFormattedText();
			}

			$fields['COMMENT_RESULT'] = array_reverse($results);
			unset($results, $result);
		}

		if (isset($fields['COMMENT_RESULT_LAST']) && (is_array($fields['COMMENT_RESULT_LAST'])))
		{
			$fields['COMMENT_RESULT_LAST'] = self::prepareText($fields['COMMENT_RESULT_LAST']['TEXT']);
		}
	}

	protected static function resolveBoolType($value)
	{
		if(is_array($value))
		{
			return array_map([self::class, 'resolveBoolType'], $value);
		}

		return \CBPHelper::getBool($value) ? 'Y' : 'N';
	}

	public static function isFeatureEnabled($documentType, $feature)
	{
		return in_array($feature, [\CBPDocumentService::FEATURE_SET_MODIFIED_BY]);
	}

	/**
	 * @param string $documentId
	 * @param string $workflowId
	 * @param int $status
	 * @param null|\CBPActivity $rootActivity
	 */
	public static function onWorkflowStatusChange($documentId, $workflowId, $status, $rootActivity)
	{
		if (
			$rootActivity
			&& $status === \CBPWorkflowStatus::Running
			&& !$rootActivity->workflow->isNew()
			&& TaskLimit::isLimitExceeded()
		)
		{
			$code =
				defined('\CBPRuntime::EXCEPTION_CODE_INSTANCE_TARIFF_LIMIT_EXCEED')
					? \CBPRuntime::EXCEPTION_CODE_INSTANCE_TARIFF_LIMIT_EXCEED
					: 402
			;
			throw new \Exception(Loc::getMessage('TASKS_BP_DOCUMENT_RESUME_RESTRICTED'), $code);
		}
	}

	// Old & deprecated below
	public static function GetJSFunctionsForFields()
	{
		return '';
	}

	public static function publishDocument($documentId)
	{
		return true;
	}

	public static function unpublishDocument($documentId)
	{
		return true;
	}

	public static function lockDocument($documentId, $workflowId)
	{
		return true;
	}

	public static function unlockDocument($documentId, $workflowId)
	{
		return true;
	}

	public static function isDocumentLocked($documentId, $workflowId)
	{
		return false;
	}

	public static function getDocumentForHistory($documentId, $historyIndex)
	{
		return static::getDocument($documentId);
	}

	public static function recoverDocumentFromHistory($documentId, $arDocument)
	{
		return true;
	}

	private static function convertDateValue($value, $multiple = false)
	{
		if (!is_array($value))
		{
			$value = [$value];
		}

		$result = [];

		foreach ($value as $val)
		{
			if (is_object($val))
			{
				$result[] = (string) $val;
			}

			if ($val && is_scalar($val))
			{
				$result[] = (string) $val;
			}
		}

		$result = array_filter($result, fn($date) => \CheckDateTime($date));

		return $multiple ? $result : reset($result);
	}

	public static function setFlowMessages(array $fields): array
	{
		$flowId = (int)($fields['FLOW_ID'] ?? 0);

		if ($flowId < 1)
		{
			return $fields;
		}

		$userLang = self::getUserLanguage((int)$fields['RESPONSIBLE_ID']);
		$flowData = FlowRegistry::getInstance()->get($flowId, ['NAME', 'OWNER_ID']);

		$taskId = $fields['ID'];
		$groupId = $fields['GROUP_ID'] ?? null;
		$taskUrl = TaskPathMaker::getPath([
			'task_id' => $taskId,
			'group_id' => $groupId,
			'action' => 'view',
		]);

		$fields['HALF_TIME_BEFORE_EXPIRE_MESSAGE'] = Loc::getMessage(
			'TASKS_FLOW_NOTIFICATION_MESSAGE_HALF_TIME_BEFORE_EXPIRE_MESSAGE',
			[
				'#TASK_URL#' => $taskUrl,
				'#TASK_TITLE#' => $fields['TITLE'],
				'{taskId}' => $taskId,
			],
			$userLang
		);

		$flowOwnerId = $flowData?->getOwnerId() ?? 0;

		$flowUrl = (new FlowPathMaker(ownerId: $flowOwnerId))
			->addQueryParam('apply_filter', 'Y')
			->addQueryParam('ID_numsel', 'exact')
			->addQueryParam('ID_from', $flowId)
			->makeEntitiesListPath()
		;

		$fields['HIMSELF_ADMIN_TASK_NOT_TAKEN_MESSAGE'] = Loc::getMessage(
			'TASKS_FLOW_NOTIFICATION_MESSAGE_HIMSELF_ADMIN_TASK_NOT_TAKEN_MESSAGE',
			[
				'#FLOW_URL#' => $flowUrl,
				'#FLOW_TITLE#' => $flowData?->getName() ?? '',
				'{flowId}' => $flowId,
			],
			$userLang
		);

		return $fields;
	}

	private static function getUserLanguage(null|int $userId): null|string
	{
		if (!$userId)
		{
			return null;
		}

		$res = UserTable::query()
			->where('ID', $userId)
			->setSelect([
				'NOTIFICATION_LANGUAGE_ID',
			])
			->exec()
			->fetchObject()
		;

		return ($res)
			? $res->getNotificationLanguageId()
			: null
			;
	}

	private static function prepareText($text): string
	{
		if (!is_string($text) || $text === '')
		{
			return '';
		}

		$text = htmlspecialchars_decode(htmlspecialcharsback($text), ENT_QUOTES);
		$text = trim(\CTextParser::clearAllTags($text));
		$text = str_replace(
			["&#91;", "&#93;"],
			["[", "]"],
			$text,
		);

		return preg_replace('/\n{3,}/', "\n\n", $text);
	}

	public static function getTriggerByCode(string $code, array $complexDocumentType): ?string
	{
		[$moduleId, $entity, $documentType] = $complexDocumentType;

		$trigger = Factory::getTriggerByCode($code);
		if ($trigger && $trigger::isSupported($documentType))
		{
			return $trigger;
		}

		return null;
	}

	public static function getStarterModuleSettings(array $complexDocumentType): TasksModuleSettings
	{
		return new \Bitrix\Tasks\Integration\Bizproc\Starter\TasksModuleSettings($complexDocumentType);
	}

	private static function getAnalyticsDataForUpdate(array $fields): ?AnalyticsData
	{
		$status = (int)($fields['STATUS'] ?? 0);

		if (in_array($status, [Status::COMPLETED, Status::SUPPOSEDLY_COMPLETED], true))
		{
			return new AnalyticsData(
				event: Analytics\Event::TaskComplete,
				category: Analytics\Category::TaskOperations,
				section: Analytics\Section::Tasks,
				subSection: Analytics\SubSection::Automation,
				element: Analytics\Element::Auto,
			);
		}

		return null;
	}
}
