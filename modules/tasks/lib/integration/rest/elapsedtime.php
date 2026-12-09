<?php
/**
 * Class implements all further interactions with "rest" module considering "elapsed item" entity.
 * This class is for REST-only purposes. When working with API directly, use \Bitrix\Tasks\Internals\Task\ElapsedTimeTable or CTaskElapsedItem instead.
 *
 * This class is for internal use only, not a part of public API.
 * It can be changed at any time without notification.
 *
 * @access private
 */

namespace Bitrix\Tasks\Integration\Rest;

use Bitrix\Main\Localization\Loc;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Provider\Query\TaskQueryBuilder;
use Bitrix\Tasks\Util\Assert;
use Bitrix\Main\ORM\Query\Result as QueryResult;

Loc::loadMessages(__FILE__);

/**
 * Class ElapsedTimeTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ElapsedTime_Query query()
 * @method static EO_ElapsedTime_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ElapsedTime_Result getById($id)
 * @method static EO_ElapsedTime_Result getList(array $parameters = [])
 * @method static EO_ElapsedTime_Entity getEntity()
 * @method static \Bitrix\Tasks\Internals\Task\ElapsedTimeObject createObject($setDefaultValues = true)
 * @method static \Bitrix\Tasks\Integration\Rest\EO_ElapsedTime_Collection createCollection()
 * @method static \Bitrix\Tasks\Internals\Task\ElapsedTimeObject wakeUpObject($row)
 * @method static \Bitrix\Tasks\Integration\Rest\EO_ElapsedTime_Collection wakeUpCollection($rows)
 */
final class ElapsedTimeTable extends \Bitrix\Tasks\Internals\Task\ElapsedTimeTable
{
	/**
	 * Prepares "parameters" argument for self::getList() according to the purposes of a REST interface
	 *
	 * @param mixed[] Initial parameters
	 * @param mixed[] Behaviour flags
	 *
	 * 	<li> USER_ID integer Current user id, mandatory.
	 * 	<li> ROW_LIMIT integer Row limit on each rest query, optional
	 * 	<li> CHECK_TASK_ACCESS boolean Narrow the selection down to the tasks the user may read.
	 * 		Defaults to true; pass false only when the caller has already verified access to every
	 * 		task it selects.
	 *
	 * @return QueryResult
	 */
	public static function getList(array $parameters = array(), $behaviour = array())
	{
		if(!is_array($behaviour))
		{
			$behaviour = array();
		}
		$behaviour['USER_ID'] = Assert::expectIntegerPositive($behaviour['USER_ID'], '$behaviour[USER_ID]');
		if(!isset($behaviour['ROW_LIMIT']))
		{
			$behaviour['ROW_LIMIT'] = false;
		}

		$runtime = array();

		if(is_array($parameters['order']) && !empty($parameters['order']))
		{
			static::parseOutSimpleAggregations(array_keys($parameters['order']), $runtime);
		}

		if(is_array($parameters['select']) && !empty($parameters['select']))
		{
			static::parseOutSimpleAggregations($parameters['select'], $runtime);
		}

		if (!isset($behaviour['CHECK_TASK_ACCESS']) || $behaviour['CHECK_TASK_ACCESS'])
		{
			static::restrictToAccessibleTasks($parameters, (int)$behaviour['USER_ID']);
		}

		$behaviour['ROW_LIMIT'] = intval($behaviour['ROW_LIMIT']);
		if($behaviour['ROW_LIMIT'] && (!isset($parameters['limit']) || ((int) $parameters['limit'] > $behaviour['ROW_LIMIT'])))
		{
			$parameters['limit'] = $behaviour['ROW_LIMIT'];
		}

		return parent::getList($parameters);
	}

	/**
	 * Narrows the selection down to the tasks the user is allowed to read.
	 *
	 * An elapsed time entry has no read rules of its own: it is visible exactly when its task is.
	 * The subquery comes from the same builder the task list runs on, so the SQL description of
	 * that visibility stays in one place and is not restated here.
	 *
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	private static function restrictToAccessibleTasks(array &$parameters, int $userId): void
	{
		$taskQuery = (new TaskQuery($userId))
			->setSelect(['ID'])
			->addWhere('ZOMBIE', 'N');

		// an admin reads every task, and the builder answers that with an unrestricted subquery
		if (!$taskQuery->needAccessCheck())
		{
			return;
		}

		$clientFilter = is_array($parameters['filter'] ?? null) ? $parameters['filter'] : [];

		$filter = [
			'@TASK_ID' => new SqlExpression(TaskQueryBuilder::build($taskQuery)->getQuery()),
		];

		// the client filter goes in as a subfilter: on its own it may carry LOGIC => OR
		if (!empty($clientFilter))
		{
			$filter[] = $clientFilter;
		}

		$parameters['filter'] = $filter;
	}

	protected static function parseOutSimpleAggregations(array $list, array &$runtime)
	{
		$legalFuncs = array('MAX', 'MIN', 'SUM', 'COUNT', 'AVG');

		foreach($list as $key)
		{
			// ORM allows objects here, e.g. ExpressionField: they are never aggregation shortcuts
			if(!is_string($key))
			{
				continue;
			}

			$key = trim(mb_strtoupper($key));
			if($key != '')
			{
				$found = array();
				if(preg_match('#^([A-Z0-9_]+)_((MAX|MIN|SUM|COUNT|AVG){1})$#', $key, $found) === 1)
				{
					$field = (string)($found[1] ?? null);
					$func = (string)($found[3] ?? null);

					if($field != '' && $func != '')
					{
						$runtime[$key] = array(
							'data_type' => 'integer',
							'expression' => array(
								$func.'(%s)',
								$field
							)
						);
					}
				}
			}
		}
	}
}
