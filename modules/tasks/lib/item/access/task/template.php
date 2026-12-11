<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2016 Bitrix
 */

namespace Bitrix\Tasks\Item\Access\Task;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\NotImplementedException;

use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TemplateModel;
use Bitrix\Tasks\Access\Permission\PermissionDictionary;
use Bitrix\Tasks\Access\Permission\TasksTemplatePermissionTable;
use Bitrix\Tasks\Access\TemplateAccessController;
use Bitrix\Tasks\Internals\Task\TemplateTable;
use Bitrix\Tasks\Item\Result;
use Bitrix\Tasks\Provider\TemplateProvider;
use Bitrix\Tasks\Util\User;

Loc::loadMessages(__FILE__);

final class Template extends \Bitrix\Tasks\Item\Access
{
	private const LEGACY_LEVELS = [
		'full',
		'read'
	];

	/* @var TemplateAccessController $accessController */
	private $accessController;
	private $templateModel;

	/**
	 * Alters query parameters to check access rights on database side
	 *
	 * @param array $query Query parameters
	 * @param mixed[] $parameters
	 * @return array
	 */
	public function addDataBaseAccessCheck($query, array $parameters = array())
	{
		global $DB, $USER_FIELD_MANAGER;

		if (!is_array($query))
		{
			throw new ArgumentTypeException('query', 'array');
		}

		$query = $this->prepareQuery($query);

		$provider = new TemplateProvider($DB, $USER_FIELD_MANAGER);
		$res = $provider->getList(
			['ID' => 'DESC'],
			[
				'BASE_TEMPLATE_ID' => 0
			],
			['ID'],
			[
				'USER_ID' => (int)($parameters['USER_ID'] ?? User::getId()),
				'USER_IS_ADMIN' => false
			],
			[]
		);

		$templateIds = [];
		while ($row = $res->Fetch())
		{
			$templateIds[] = $row['ID'];
		}

		$query['filter'] = [
			'LOGIC' => 'AND',
			$query['filter'],
			'@ID' => $templateIds ?: [0],
		];

		return $query;
	}

	private function prepareQuery(array $query): array
	{
		foreach (['filter', 'select', 'order'] as $parameter)
		{
			if (isset($query[$parameter]) && !is_array($query[$parameter]))
			{
				throw new ArgumentTypeException($parameter, 'array');
			}
		}

		$fields = TemplateTable::getEntity()->getScalarFields();
		$query['filter'] = $this->prepareFilter($query['filter'] ?? [], $fields);

		foreach ($query['order'] ?? [] as $key => $value)
		{
			$this->validateField(is_numeric($key) ? $value : $key, $fields, 'order');
		}

		$select = [];
		foreach ($query['select'] ?? ['*'] as $key => $value)
		{
			if ($value === '*')
			{
				$select = array_merge($select, array_keys($fields));
			}
			else
			{
				$this->validateField($value, $fields, 'select');
				if (is_numeric($key))
				{
					$select[] = $value;
				}
				else
				{
					$select[$key] = $value;
				}
			}
		}
		$query['select'] = $select;

		return $query;
	}

	private function prepareFilter(array $filter, array $fields): array
	{
		$sqlWhere = new \CSQLWhere();
		foreach ($filter as $key => $value)
		{
			if ($key === 'LOGIC')
			{
				if (!is_string($value) || !in_array(strtoupper($value), ['AND', 'OR', 'NOT'], true))
				{
					throw new ArgumentException('Invalid filter logic', 'filter');
				}
				continue;
			}

			if (is_numeric($key))
			{
				if (!is_array($value))
				{
					throw new ArgumentTypeException('filter', 'array');
				}
				$filter[$key] = $this->prepareFilter($value, $fields);
				continue;
			}

			$operation = $sqlWhere->makeOperation($key);
			$this->validateField($operation['FIELD'], $fields, 'filter');
			if (
				$operation['FIELD'] === 'ID'
				&& $value === []
				&& in_array($operation['OPERATION'], ['E', 'I', 'SE', 'IN', 'N', 'NI', 'SN', 'NIN'], true)
			)
			{
				// No template has ID 0: empty inclusion matches nothing, empty exclusion matches everything.
				$filter[$key] = [0];
			}
		}

		return $filter;
	}

	private function validateField(mixed $field, array $fields, string $parameter): void
	{
		if (!is_string($field) || !isset($fields[$field]))
		{
			throw new ArgumentException('Only scalar template fields are allowed in ' . $parameter, $parameter);
		}
	}

	public function canRead($item, $userId = 0)
	{
		$accessController = $this->getAccessController($item->getUserId());
		$res = $accessController->check(ActionDictionary::ACTION_TEMPLATE_READ, $this->getTemplateModel($item));
		return $this->makeResult($res, 'read');
	}

	public function canFetchData($item, $userId = 0)
	{
		return $this->canRead($item, $userId);
	}

	public function canUpdate($item, $userId = 0)
	{
		$accessController = $this->getAccessController($item->getUserId());
		$res = $accessController->check(ActionDictionary::ACTION_TEMPLATE_EDIT, $this->getTemplateModel($item));
		return $this->makeResult($res, 'update');
	}

	public function canDelete($item, $userId = 0)
	{
		$accessController = $this->getAccessController($item->getUserId());
		$res = $accessController->check(ActionDictionary::ACTION_TEMPLATE_REMOVE, $this->getTemplateModel($item));
		return $this->makeResult($res, 'delete');
	}

	public function canCreate($item, $userId = 0)
	{
		$accessController = $this->getAccessController($item->getUserId());
		$res = $accessController->check(ActionDictionary::ACTION_TEMPLATE_CREATE, $this->getTemplateModel($item));
		return $this->makeResult($res, 'create');
	}

	public function canUpdateRights($item, $userId = 0)
	{
		$accessController = $this->getAccessController($item->getUserId());
		$res = $accessController->check(
			ActionDictionary::ACTION_TEMPLATE_CHANGE_RIGHTS,
			$this->getTemplateModel($item)
		);

		return $this->makeResult($res, 'update');
	}

	/**
	 * Grant access level to a specified template for a specified group, and then saves the template
	 *
	 * @param $templateId
	 * @param $groupCode
	 * @param $level
	 * @param array $parameters
	 * @return Result
	 * @throws NotImplementedException
	 * @throws \Exception
	 */
	public static function grantAccessLevel($templateId, $groupCode, $level, array $parameters = array())
	{
		$result = new Result();

		$templateId = intval($templateId);
		$groupCode = trim((string) $groupCode);
		$level = trim((string) $level);

		if(!$templateId || !$groupCode || !$level)
		{
			$result->addError('ILLEGAL_ARGUMENT', 'Illegal argument');
		}

		if(!in_array($level, self::LEGACY_LEVELS))
		{
			$result->addError('ILLEGAL_ARGUMENT', 'Unknown access level to grant');
		}

		$checkRights = !($parameters['CHECK_RIGHTS'] === false);
		if($checkRights)
		{
			throw new NotImplementedException('CHECK_RIGHTS === true is not supported currently');
		}

		if($result->isSuccess())
		{
			$wereErrors = false;
			$saveResults = [];

			$saveResult = new \Bitrix\Tasks\Util\Result();

			$neededLevel = PermissionDictionary::TEMPLATE_VIEW;

			if ($level === 'full')
			{
				$neededLevel = PermissionDictionary::TEMPLATE_FULL;
			}

			$addResult = TasksTemplatePermissionTable::add([
				'TEMPLATE_ID' 		=> $templateId,
				'ACCESS_CODE' 		=> $groupCode,
				'PERMISSION_ID' 	=> $neededLevel,
				'VALUE' 			=> 1
			]);
			if(!$addResult->isSuccess())
			{
				$saveResult->adoptErrors($addResult);
				$wereErrors = true;
			}

			$saveResults[] = $saveResult;

			$result->setData($saveResults);
			if($wereErrors)
			{
				$result->addWarning('ACTION_INCOMPLETE', 'Some levels were not granted');
			}
		}

		return $result;
	}

	public static function revokeAccessLevel($templateId, $userId, $level)
	{
		// todo
	}

	public static function revokeAll($templateId, array $parameters = array())
	{
		$result = new Result();

		$templateId = intval($templateId);

		if(!$templateId)
		{
			$result->addError('ILLEGAL_ARGUMENT', 'Illegal argument');
		}

		$checkRights = !($parameters['CHECK_RIGHTS'] === false);
		if($checkRights)
		{
			throw new NotImplementedException('CHECK_RIGHTS === true is not supported currently');
		}

		if($result->isSuccess())
		{
			// just kill them all at low level, without any check
			$dc = TasksTemplatePermissionTable::class;
			$grants = $dc::getList(array('filter' => array('=TEMPLATE_ID' => $templateId)))->fetchAll();
			$wereErrors = false;
			$delResults = array();
			foreach($grants as $grant)
			{
				$delResult = $dc::delete($grant['ID']);
				if(!$delResult->isSuccess())
				{
					$wereErrors = true;
				}

				$delResults[] = $delResult;
			}

			if($wereErrors)
			{
				$result->addWarning('ACTION_INCOMPLETE', 'Some grants were not removed');
			}

			$result->setData($delResults);
		}

		return $result;
	}

	private function getAccessController($userId = 0): TemplateAccessController
	{
		if (!$this->accessController)
		{
			$userId = ($userId ?: (int) User::getId());
			$this->accessController = new TemplateAccessController($userId);
		}
		return $this->accessController;
	}

	private function getTemplateModel($item)
	{
		if (!$this->templateModel)
		{
			$this->templateModel = TemplateModel::createFromId((int) $item->id);
		}
		return $this->templateModel;
	}

	private function makeResult($res, $operation)
	{
		$result = new Result();

		if (!$this->isEnabled())
		{
			return $result;
		}

		if (!$res)
		{
			$result->addError('ACCESS_DENIED', Loc::getMessage('TASKS_TASK_TEMPLATE_ACCESS_DENIED', array(
				'#OP_NAME#' => Loc::getMessage('TASKS_COMMON_OP_'.mb_strtoupper($operation))
			)));
		}
		return $result;
	}
}
