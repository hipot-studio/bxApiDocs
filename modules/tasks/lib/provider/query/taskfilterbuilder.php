<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2023 Bitrix
 */

namespace Bitrix\Tasks\Provider\Query;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Entity\DateField;
use Bitrix\Main\ObjectException;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\Entity\Query\Filter\ConditionTree;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\Condition;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Comments\Internals\Comment;
use Bitrix\Tasks\Internals\Counter\CounterDictionary;
use Bitrix\Tasks\Internals\Counter\CounterTable;
use Bitrix\Tasks\Internals\Counter\Deadline;
use Bitrix\Tasks\Internals\DataBase\CrmItemIndex;
use Bitrix\Tasks\Internals\Log\Logger;
use Bitrix\Tasks\Internals\Task\LabelTable;
use Bitrix\Tasks\Internals\Task\MemberTable;
use Bitrix\Tasks\Internals\Task\MetaStatus;
use Bitrix\Tasks\Internals\Task\ProjectDependenceTable;
use Bitrix\Tasks\Internals\Task\RelatedTable;
use Bitrix\Tasks\Internals\Task\SearchIndexTable;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\Task\TaskTagTable;
use Bitrix\Tasks\Internals\Task\Template\TemplateDependenceTable;
use Bitrix\Tasks\Internals\Task\TemplateTable;
use Bitrix\Tasks\Internals\Task\UserOptionTable;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Internals\UserOption\Option;
use Bitrix\Tasks\Kanban\TaskStageTable;
use Bitrix\Tasks\Provider\Exception\InvalidFilterException;
use Bitrix\Tasks\Provider\TasksUFManager;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Util\Entity\DateTimeField;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Integration\CRM\Repository\Mapper\CrmIdMapper;

class TaskFilterBuilder
{
	public const FILTER_PERSONAL_KANBAN_UNPLANNED = 'PERSONAL_KANBAN_UNPLANNED';

	private const FILTER_ROLE_KEY = '::SUBFILTER-ROLEID';

	private const OPERATION_EQUAL = '=';
	private const OPERATION_NOT_EQUAL = '!=';
	private const OPERATION_LIKE = '%';
	private const OPERATION_NOT_LIKE = '!%';
	private const OPERATION_ASK = '?';
	private const OPERATION_GREAT_LESS = '><';
	private const OPERATION_MATCH_EQ = '*=';
	private const OPERATION_MATCH_LIKE = '*%';
	private const OPERATION_MATCH = '*';
	private const OPERATION_NOT_NULL = '!><';
	private const OPERATION_GREAT_EQ = '>=';
	private const OPERATION_GREAT = '>';
	private const OPERATION_LESS_EQ = '<=';
	private const OPERATION_LESS = '<';
	private const OPERATION_NOT = '!';
	private const OPERATION_LEGACY = '#';
	private const OPERATION_IN = '@';
	private const OPERATION_DEFAULT = 'DEF';

	private const CAST_NUMBER = 'number';
	private const CAST_NUMBER_WO_NULLS = 'number_wo_nulls';
	private const CAST_REFERENCE = 'reference';
	private const CAST_NULL_OR_ZERO = 'null_or_zero';
	private const CAST_STRING = 'string';
	private const CAST_FULLTEXT = 'fulltext';
	private const CAST_STRING_EQ = 'string_equal';
	private const CAST_DATE = 'date';
	private const CAST_DATE_STRING = 'date_string';
	private const CAST_LEFT_EXIST = 'left_existence';

	// Subquery alias for the CRM binding storage, so its columns stay distinguishable from the outer task.
	private const CRM_ITEM_ALIAS = 'm';

	private TaskQuery $query;
	private TasksUFManager $ufManager;

	private int $userId;
	private int $behalfUserId;
	private array $runtimeFields = [];

	public function __construct(TaskQuery $query)
	{
		$this->query = $query;
		$this->userId = $query->getUserId();
		$this->behalfUserId = $query->getBehalfUser();
		$this->ufManager = TasksUFManager::getInstance();
	}

	/**
	 * @return ConditionTree|null
	 * @throws InvalidFilterException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function build(): ?ConditionTree
	{
		$filter = $this->query->getWhere();
		$conditionTree = $this
			->optimizeFilter($filter)
			->translateFilter($filter);

		return $conditionTree;
	}

	/**
	 * @return array
	 */
	public function getRuntimeFields(): array
	{
		return $this->runtimeFields;
	}

	/**
	 * @param array $filter
	 * @return ConditionTree|null
	 * @throws InvalidFilterException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function translateFilter(array $filter): ?ConditionTree
	{
		$connection = \Bitrix\Main\Application::getConnection();
		$helper = $connection->getSqlHelper();

		$filterFields = $this->getFilteredFields($filter);

		if (
			array_key_exists('ONLY_ROOT_TASKS', $filter)
			&& $filter['ONLY_ROOT_TASKS'] === 'Y'
			&&
			(
				in_array('FULL_SEARCH_INDEX', $filterFields)
				|| in_array('EXACT_SEARCH_INDEX', $filterFields)
				|| in_array('COMMENT_SEARCH_INDEX', $filterFields)
			)
		)
		{
			unset($filter['ONLY_ROOT_TASKS']);
		}

		if (
			array_key_exists('SAME_GROUP_PARENT_EX', $filter)
			&& $filter['SAME_GROUP_PARENT_EX'] === 'Y'
		)
		{
			unset($filter['SAME_GROUP_PARENT']);
		}

		$conditionTree = Query::filter();

		$filterCount = count($filter);
		$logicOr = false;
		$dateFiltersToWrap = [];

		if (isset($filter['::LOGIC']))
		{
			$filterCount = $filterCount - 1;

			switch ($filter['::LOGIC'])
			{
				case 'AND':
					$conditionTree->logic('and');
					break;
				case 'OR':
					$conditionTree->logic('or');
					$logicOr = true;
					break;
				default:
					throw new InvalidFilterException('Unknown logic in filter');
			}
		}

		foreach ($filter as $key => $val)
		{
			// Skip meta-key
			if ($key === '::LOGIC')
			{
				continue;
			}

			// Skip markers
			if ($key === '::MARKERS')
			{
				continue;
			}

			if ($this->isSubFilter($key))
			{
				if (!is_array($val))
				{
					throw new ArgumentException('Invalid filter value: ' . var_export($val, true));
				}
				if ($key === '::SUBFILTER-MEMBER_UNION' && in_array('COUNT', $this->query->getSelect(), true))
				{
					$subFilter = $this->buildMemberUnionIdsFilter($val);
					if ($subFilter !== null)
					{
						$conditionTree->where($subFilter);

						continue;
					}
				}
				$subFilter = $this->translateFilter($val);
				$subFilter && $conditionTree->where($subFilter);
				continue;
			}

			$key = ltrim($key);

			// This type of operations should be processed in special way
			// Fields like "META:DEADLINE_TS" will be replaced to "DEADLINE"
			if (mb_substr($key, -3) === '_TS')
			{
				$subFilter = $this->translateFilterTs($key, $val);
				if ($subFilter)
				{
					$conditionTree->where($subFilter);
				}
				continue;
			}

			$operation = $this->parseOperation($key);
			$field = $key;
			if ($operation !== self::OPERATION_DEFAULT)
			{
				$field = mb_substr($key, mb_strlen($operation));
			}

			switch ($field)
			{
				case "META::ID_OR_NAME":
					if (
						empty($val)
						|| !is_scalar($val)
					)
					{
						break;
					}

					$subFilter = Query::filter();
					$subFilter
						->logic('or')
						->where('ID', (int)$val);

					$val = strtoupper((string)$val);
					if ($this->query->needTitleEscape())
					{
						$val = $this->escapeStencilCharacters($val);
					}
					$subFilter->whereLike('TITLE', '%' . $val . '%');

					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case "GROUP_ID":
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_NUMBER);
					if ($subFilter)
					{
						if (
							$operation === self::OPERATION_NOT
							&& is_array($val)
							&& count(array_unique(array_values($val))) > 1
						)
						{
							// Multi-value exclusion runs through whereNotIn, which drops GROUP_ID IS NULL rows
							// (NULL NOT IN (...) is unknown); keep "no project" tasks (NULL or 0) in the selection.
							$subFilter = Query::filter()
								->logic('or')
								->where($subFilter)
								->whereNull('GROUP_ID')
								->where('GROUP_ID', 0);
						}
						$conditionTree->where($subFilter);
					}
					break;

				case "PARENT_ID":
				case "STATUS_CHANGED_BY":
				case "FORUM_TOPIC_ID":
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_NUMBER);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case "ID":
				case "PRIORITY":
				case "CREATED_BY":
				case "RESPONSIBLE_ID":
				case "STAGE_ID":
				case "TIME_ESTIMATE":
				case "FORKED_BY_TEMPLATE_ID":
				case "DEADLINE_COUNTED":
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_NUMBER_WO_NULLS);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					elseif ($field === 'ID')
					{
						Logger::logWarn('Pay attention! Providing an empty ID filter may fetch all tasks.');
					}
					break;

				case "REFERENCE:RESPONSIBLE_ID":
					$subFilter = $this->createSubfilter('RESPONSIBLE_ID', $val, $operation, self::CAST_REFERENCE);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case "REFERENCE:START_DATE_PLAN":
					$subFilter = $this->createSubfilter('START_DATE_PLAN', $val, $operation, self::CAST_REFERENCE);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case 'META:GROUP_ID_IS_NULL_OR_ZERO':
					$subFilter = $this->createSubfilter('GROUP_ID', $val, $operation, self::CAST_NULL_OR_ZERO);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case "CHANGED_BY":
					$field = new ExpressionField(
						'CHANGED_BY' . mt_rand(1000, 9999),
						'CASE WHEN %1$s IS NULL THEN %2$s ELSE %1$s END',
						["CHANGED_BY", "CREATED_BY"]
					);
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_NUMBER);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case 'GUID':
				case 'TITLE':
					if (is_scalar($val))
					{
						if ($this->isTitleMaskFilter($field, $operation, $val))
						{
							$conditionTree->whereLike($field, $val);

							break;
						}

						if (
							$this->query->needTitleEscape()
							&& ($field !== 'TITLE' || $operation !== self::OPERATION_EQUAL)
						)
						{
							$val = $this->escapeStencilCharacters($val);
						}
						$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_STRING);
						if ($subFilter)
						{
							$conditionTree->where($subFilter);
						}
						break;
					}

					if (
						is_array($val)
						&& in_array($operation, [self::OPERATION_NOT, self::OPERATION_EQUAL, self::OPERATION_DEFAULT])
					)
					{
						$subFilter = Query::filter();

						if ($operation === self::OPERATION_NOT)
						{
							$subFilter->logic('and');
						}
						else
						{
							$subFilter->logic('or');
						}

						$conditions = false;
						foreach ($val as $row)
						{
							if (!is_scalar($row))
							{
								continue;
							}

							$conditions = true;

							if ($this->query->needTitleEscape())
							{
								$val = $this->escapeStencilCharacters($row);
							}
							$subFilter->where($this->createSubfilter($field, $val, $operation, self::CAST_STRING));
						}

						if ($conditions)
						{
							$conditionTree->where($subFilter);
						}

						break;
					}

					break;

				case 'EXACT_SEARCH_INDEX':
					// Match the escaped value persisted by SearchIndexTable::set().
					$searchIndex = $helper->forSql((string)$val);
					$pattern = '%' . strtr($searchIndex, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
					$operator = $connection->getType() === 'pgsql' ? 'ILIKE' : 'LIKE';
					$tableName = SearchIndexTable::getTableName();
					$searchScope = '';
					if ($this->query->getParam('SEARCH_TASK_ONLY'))
					{
						$searchScope = ' AND TSIE.MESSAGE_ID = 0';
					}
					elseif ($this->query->getParam('SEARCH_COMMENT_ONLY'))
					{
						$searchScope = ' AND TSIE.MESSAGE_ID != 0';
					}

					// Keep the index lookup per task; EXISTS can be flattened into a full scan.
					$subSql = $helper->getTopSql(
						"SELECT 1 FROM {$tableName} TSIE WHERE TSIE.TASK_ID = %s"
						. " AND TSIE.SEARCH_INDEX {$operator} '"
						. $this->prepareForSprintf($helper->forSql($pattern)) . "' ESCAPE '!'"
						. $searchScope,
						1
					);
					$conditionTree->whereExpr("({$subSql}) = 1", ['ID']);
					break;

				case 'FULL_SEARCH_INDEX':
				case 'COMMENT_SEARCH_INDEX':
					$subFilter = $this->createSubfilter(TaskQueryBuilder::ALIAS_SEARCH_FULL . '.SEARCH_INDEX', $val, $operation, self::CAST_FULLTEXT);

					if (!$subFilter)
					{
						break;
					}

					$join = Join::on('this.ID', 'ref.TASK_ID');
					if ($this->query->getParam('SEARCH_TASK_ONLY'))
					{
						$join->where('ref.MESSAGE_ID', 0);
					}
					else
					{
						if (
							$field === 'COMMENT_SEARCH_INDEX'
							|| $this->query->getParam('SEARCH_COMMENT_ONLY')
						)
						{
							$join->where('ref.MESSAGE_ID', '!=', 0);
						}
					}

					$subQuery = (new Query(TaskTable::getEntity()));
					$subQuery->setSelect(['ID']);
					$subQuery->where($subFilter);
					$subQuery->registerRuntimeField(
						TaskQueryBuilder::ALIAS_SEARCH_FULL,
						(new ReferenceField(
							TaskQueryBuilder::ALIAS_SEARCH_FULL,
							SearchIndexTable::getEntity(),
							$join
						))->configureJoinType('inner')
					);

					$subSql = $subQuery->getQuery();
					$conditionTree->whereIn('ID', new SqlExpression($subSql));
					break;

				case 'TAG':
					if (empty($val))
					{
						break;
					}

					if (!is_array($val))
					{
						$val = [$val];
					}

					$tags = array_filter(
						array_map(
							function (string $tag)
							{
								return ($tag ? Emoji::encode(trim($tag)) : false);
							},
							$val
						)
					);

					$tagsCount = count($tags);
					if ($tagsCount === 0)
					{
						break;
					}

					if ($operation === self::OPERATION_NOT)
					{
						// Per-task exclusion: drop a task if it carries any of the named tags (any tag count).
						$conditionTree->where($this->buildTagExclusionSubfilter($tags));
						break;
					}

					if ($tagsCount === 1) // simplify in case of 1 tag
					{
						$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_TAG_NAME);
						$conditionTree->where(TaskQueryBuilder::ALIAS_TASK_TAG_NAME . '.NAME', $tags[0]);

						break;
					}

					// Union of >=2 tags: the sibling key META:TAG_UNION selects "any" (OR); the default is "all" (AND).
					$union = mb_strtolower((string)($filter['META:TAG_UNION'] ?? 'and'));
					if ($union === 'or')
					{
						// "Any of the names" is the single-tag join with a list of names instead of one: the
						// uncorrelated "ID IN (SELECT TASK_ID ...)" would build every task carrying a popular tag
						// before the outer filter, the access check and the pagination narrow the candidate set.
						// Registering the join is what makes the query DISTINCT, so a task carrying several of the
						// names stays a single row (see TaskQueryBuilder::buildJoin).
						$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_TAG_NAME);
						$conditionTree->whereIn(TaskQueryBuilder::ALIAS_TASK_TAG_NAME . '.NAME', $tags);

						break;
					}

					$conditionTree->whereIn(
						'ID',
						new SqlExpression($this->buildAllTagsTaskIdSubQuery($tags, $tagsCount))
					);
					break;

				case 'META:TAG_UNION':
					// Consumed as a sibling of the TAG case; produces no condition on its own.
					break;

				case 'META:TAG_IS_EMPTY':
					if ($val)
					{
						$conditionTree->where($this->buildTagAbsenceSubfilter());
					}
					break;

				case 'TAG_ID':
					$val = (int)$val;
					if ($val < 0)
					{
						break;
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_TAG);
					$conditionTree->where(TaskQueryBuilder::ALIAS_TASK_TAG . '.TAG_ID', $val);
					break;

				case 'FLOW':
				case 'FLOW_ID':
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_FLOW_ID);
					$subFilter = $this->createSubfilter(TaskQueryBuilder::ALIAS_TASK_FLOW_ID . '.FLOW_ID', $val, $operation, self::CAST_NUMBER);
					$conditionTree->where($subFilter);
					break;

				case 'SPRINT_ID':
				case 'BACKLOG_ID':
					$subFilter = $this->createSubfilter(
						TaskQueryBuilder::ALIAS_SCRUM_ITEM . ".ENTITY_ID",
						$val,
						$operation,
						self::CAST_NUMBER
					);

					if (!$subFilter)
					{
						break;
					}

					$entityForm = $field === 'SPRINT_ID' ? EntityForm::SPRINT_TYPE : EntityForm::BACKLOG_TYPE;

					$condition = new Condition(
						TaskQueryBuilder::getScrumEntityAliasByItem(TaskQueryBuilder::ALIAS_SCRUM_ITEM) . '.ENTITY_TYPE',
						'=',
						$entityForm);

					$subFilter->logic('and');
					$subFilter->addCondition($condition);

					$conditionTree->where($subFilter);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_SCRUM_ITEM);
					break;

				case 'REAL_STATUS':
					$containCompletedSprint =
						is_array($val) && in_array(EntityForm::STATE_COMPLETED_IN_ACTIVE_SPRINT, $val, true);
					$val = $this->removeStatusForActiveSprint($val);
					$subFilter = $this->createSubfilter('STATUS', $val, $operation, self::CAST_NUMBER);
					if ($containCompletedSprint)
					{
						$scrumFilter = Query::filter()
							->logic('and')
							->whereNotNull(TaskQueryBuilder::ALIAS_SCRUM_ITEM . '.ID')
							->where(TaskQueryBuilder::getScrumEntityAliasByItem(TaskQueryBuilder::ALIAS_SCRUM_ITEM) . '.STATUS', EntityForm::SPRINT_ACTIVE)
							->where('STATUS', Status::COMPLETED);

						if ($subFilter)
						{
							$subFilter = Query::filter()
								->logic('or')
								->where($subFilter)
								->where($scrumFilter);
						}
						else
						{
							$subFilter = $scrumFilter;
						}
						$this->registerRuntimeField(TaskQueryBuilder::ALIAS_SCRUM_ITEM);
					}
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case 'VIEWED':
					$field = new ExpressionField(
						'VIEWED_' . mt_rand(1000, 9999),
						'
							CASE
								WHEN
									%1$s IS NULL
									AND
									(%2$s = ' . Status::NEW . ' OR %2$s = ' . Status::PENDING . ')
								THEN
									0
								ELSE
									1
							END
						',
						[TaskQueryBuilder::ALIAS_TASK_VIEW . '.USER_ID', 'STATUS']
					);
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_NUMBER);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_VIEW);
					break;

				case "STATUS_EXPIRED":
					$subFilter = Query::filter()
						->logic('and')
						->where('DEADLINE', '<', new SqlExpression('NOW()'))
						->whereNot('STATUS', Status::SUPPOSEDLY_COMPLETED)
						->whereNot('STATUS', Status::COMPLETED)
						->where(
							Query::filter()
								->logic('or')
								->whereNot('STATUS', Status::DECLINED)
								->whereNot('RESPONSIBLE_ID', $this->behalfUserId)
						);

					if ($operation === self::OPERATION_NOT)
					{
						$conditionTree->whereNot($subFilter);
					}
					else
					{
						$conditionTree->where($subFilter);
					}
					break;

				case "STATUS_NEW": // viewed by a specified user + status is either new or pending
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_VIEW);

					$subFilter = Query::filter()
						->logic('and')
						->whereNull(TaskQueryBuilder::ALIAS_TASK_VIEW . '.USER_ID')
						->whereNot('CREATED_BY', $this->behalfUserId)
						->where(
							Query::filter()
								->logic('or')
								->where('STATUS', Status::NEW)
								->where('STATUS', Status::PENDING)
						);

					if ($operation === self::OPERATION_NOT)
					{
						$conditionTree->whereNot($subFilter);
					}
					else
					{
						$conditionTree->where($subFilter);
					}
					break;

				// the column counters of the «Сроки» view translate a STATUS condition on their own and
				// lean on this expression giving the real status back on the values 4 and 5 while making
				// its own values negative. A new branch able to answer 4 or 5 breaks that, so it has to be
				// mirrored there, see \Bitrix\Tasks\Kanban\StageCounterExpression (Mantis 198415)
				case "STATUS":
					$field = new ExpressionField(
						"STATUS_" . mt_rand(1000, 9999),
						'
							CASE WHEN 
								%1$s < ' . $helper->addSecondsToDateTime(Deadline::getDeadlineTimeLimit()) . '
								AND %1$s >= NOW()
								AND %2$s != ' . Status::SUPPOSEDLY_COMPLETED . '
								AND %2$s != ' . Status::COMPLETED . '
								AND (
									%2$s != ' . Status::DECLINED . '
									OR %3$s != ' . $this->behalfUserId . '
								)
							THEN
								' . MetaStatus::EXPIRED_SOON . '
							WHEN
								%1$s < NOW() 
								AND %2$s != ' . Status::SUPPOSEDLY_COMPLETED . '
								AND %2$s != ' . Status::COMPLETED . '
								AND (
									%2$s != ' . Status::DECLINED . '
									OR %3$s != ' . $this->behalfUserId . '
								)
							THEN
								' . MetaStatus::EXPIRED . '
							WHEN
								%5$s IS NULL
								AND %4$s != ' . $this->behalfUserId . '
								AND (
									%2$s = ' . Status::NEW . '
									OR %2$s = ' . Status::PENDING . '
								)
							THEN
								' . MetaStatus::UNSEEN . '
							ELSE
								%2$s
							END
						',
						["DEADLINE",
							"STATUS",
							"RESPONSIBLE_ID",
							"CREATED_BY",
							TaskQueryBuilder::ALIAS_TASK_VIEW . ".USER_ID"]
					);

					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_NUMBER);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_VIEW);
					break;

				case 'MARK':
				case 'XML_ID':
				case 'SITE_ID':
				case 'ADD_IN_REPORT':
				case 'ALLOW_TIME_TRACKING':
				case 'ALLOW_CHANGE_DEADLINE':
				case 'MATCH_WORK_TIME':
				case 'IS_REGULAR':
				case 'ZOMBIE':
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_STRING_EQ);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case 'REPLICATE': // "Active repeat" (SC-S-011): active repeat, resolved via the source
					// flag for source tasks and via the parent template for forked instances.
					$conditionTree->where($this->createActiveReplicationSubfilter((string)$val));
					break;

				case 'REGULAR': // "Regular task" (ALG-03): regular = REPLICATE='Y' OR FORKED_BY_TEMPLATE_ID>0
					$conditionTree->where($this->createRegularityScopeSubfilter((string)$val));
					break;

				case 'REPLICATE_TYPE': // "Regularity type" (ALG-03): always gated by the regular predicate
					// An unselected type arrives from the filter UI as an empty array. It must be a
					// no-op - NOT (int)[]=0="By schedule", which would silently drop every non-schedule
					// active repeat. The schedule type (0) is a valid falsy value and must still apply.
					if (is_array($val))
					{
						$val = $val === [] ? null : reset($val);
					}
					if ($val === null || $val === '' || $val === false)
					{
						break;
					}
					$this->applyRegularityTypeFilter($conditionTree, (int)$val);
					break;

				case "END_DATE_PLAN":
				case "START_DATE_PLAN":
				case "DATE_START":
				case "DEADLINE":
				case "CREATED_DATE":
				case "CLOSED_DATE":
					$subFilter = $this->createSubfilter($field, $val, $operation, self::CAST_DATE);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				case "CHANGED_DATE":
				case "ACTIVITY_DATE":
					$dateFiltersToWrap[$field][] = $this->createSubfilter($field, $val, $operation, self::CAST_DATE);
					$dateFiltersToWrap['CREATED_DATE'][] = $this->createSubfilter('CREATED_DATE', $val, $operation, self::CAST_DATE);
					break;

				case 'META:ACCOMPLICE_IS_EMPTY':
				case 'META:AUDITOR_IS_EMPTY':
					$memberType = ($field === 'META:ACCOMPLICE_IS_EMPTY')
						? MemberTable::MEMBER_TYPE_ACCOMPLICE
						: MemberTable::MEMBER_TYPE_AUDITOR;

					$conditionTree->where($this->buildMemberAbsenceSubfilter($memberType));
					break;

				case "ACCOMPLICE":
				case "AUDITOR":
					if (!is_array($val))
					{
						$val = [$val];
					}
					$val = array_filter($val);
					if (empty($val))
					{
						break;
					}

					$memberType = ($field === 'ACCOMPLICE')
						? MemberTable::MEMBER_TYPE_ACCOMPLICE
						: MemberTable::MEMBER_TYPE_AUDITOR;

					if ($operation === self::OPERATION_NOT)
					{
						// Per-task exclusion: keep a task only if it has no member of this type among $val.
						$conditionTree->where($this->buildMemberAbsenceSubfilter($memberType, $val));
						break;
					}

					// Inside the OR group of member fields the sibling key META:MEMBER_UNION marks the condition as
					// a variant of the match. The join would multiply the rows of every task with several members
					// of this type, and the DISTINCT that hides the fanout is set over the whole selection, not
					// over the branch (see TaskQueryBuilder::buildJoin).
					if (mb_strtolower((string)($filter['META:MEMBER_UNION'] ?? '')) === 'or')
					{
						$conditionTree->where($this->buildMemberPresenceSubfilter($memberType, $val));

						break;
					}

					$alias = ($field === 'ACCOMPLICE')
						? TaskQueryBuilder::ALIAS_TASK_MEMBER_ACCOMPLICE
						: TaskQueryBuilder::ALIAS_TASK_MEMBER_AUDITOR;

					$conditionTree->where(
						Query::filter()
							->logic('and')
							->where($alias . '.TYPE', $memberType)
							->whereIn($alias . '.USER_ID', $val)
					);
					$this->registerRuntimeField($alias);
					break;

				case 'META:MEMBER_UNION':
					// Consumed as a sibling of the ACCOMPLICE and AUDITOR cases; produces no condition on its own.
					break;

				case "PERIOD":
				case "ACTIVE":
					$startValue = $val['START'] ?? null;
					$endValue = $val['END'] ?? null;
					if (is_null($startValue) && is_null($endValue))
					{
						break;
					}

					$dateStart = null;
					if (!is_null($startValue))
					{
						$dateStart = new DateTime($startValue);
					}

					$dateEnd = null;
					if (!is_null($endValue))
					{
						$dateEnd = new DateTime($endValue);
					}

					$subFilter = null;
					if (
						$dateStart
						&& $dateEnd
					)
					{
						$subFilter = Query::filter()
							->logic('or')
							->where(
								Query::filter()
									->logic('and')
									->where('CREATED_DATE', '>=', $dateStart)
									->where('CLOSED_DATE', '<=', $dateEnd)
							)
							->where(
								Query::filter()
									->logic('and')
									->where('CHANGED_DATE', '>=', $dateStart)
									->where('CHANGED_DATE', '<=', $dateEnd)
							)
							->where(
								Query::filter()
									->logic('and')
									->where('CREATED_DATE', '<=', $dateStart)
									->whereNull('CLOSED_DATE')
							);
					}
					elseif ($dateStart)
					{
						$subFilter = Query::filter()
							->logic('or')
							->where('CREATED_DATE', '>=', $dateStart)
							->where('CHANGED_DATE', '>=', $dateStart);
					}
					elseif ($dateEnd)
					{
						$subFilter = Query::filter()
							->logic('and')
							->where('CLOSED_DATE', '<=', $dateStart)
							->where('CHANGED_DATE', '<=', $dateEnd);
					}

					!is_null($subFilter) && $conditionTree->where($subFilter);
					break;

				case 'DOER':
					$conditionTree->where(
						Query::filter()
							->logic('or')
							->where('RESPONSIBLE_ID', $val)
							->where(
								Query::filter()
									->logic('and')
									->where(TaskQueryBuilder::ALIAS_TASK_MEMBER . '.USER_ID', $val)
									->where(TaskQueryBuilder::ALIAS_TASK_MEMBER . '.TYPE', MemberTable::MEMBER_TYPE_ACCOMPLICE)
							)
					);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_MEMBER);
					break;

				case 'MEMBER':
					$conditionTree->where(
						Query::filter()
							->logic('or')
							->where('CREATED_BY', $val)
							->where('RESPONSIBLE_ID', $val)
							->where(
								Query::filter()
									->logic('and')
									->where(TaskQueryBuilder::ALIAS_TASK_MEMBER . '.USER_ID', $val)
							)
					);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_MEMBER);
					break;

				case 'DEPENDS_ON':
					if (empty($val))
					{
						break;
					}
					if (!is_array($val))
					{
						$val = [$val];
					}

					// The link is undirected, so both of its columns are resolved into an id list by a
					// single query here. An EXISTS per side joined by OR costs the list query its
					// semi-join: both sub-selects become dependent and run for every candidate row.
					$relatedTaskIds = $this->resolveRelatedTaskIds($val);
					if (empty($relatedTaskIds))
					{
						// whereIn() drops an empty list without a trace, leaving the list unfiltered
						$conditionTree->where('ID', 0);
						break;
					}

					$conditionTree->whereIn('ID', $relatedTaskIds);
					break;

				case 'DEPENDS_ON_TEMPLATE':
					if (empty($val))
					{
						break;
					}
					if (!is_array($val))
					{
						$val = [$val];
					}

					$subQuery = TaskQueryBuilder::createQuery(
						TaskQueryBuilder::ALIAS_TASK_DEPENDS_TEMPLATE,
						TemplateDependenceTable::getEntity()
					);
					$subQuery->setSelect(['*']);
					$subQuery->whereIn('TEMPLATE_ID', $val);
					$subQuery->where('DEPENDS_ON_ID', new SqlExpression('%s'));

					$subFilter = Query::filter();
					$subFilter->whereExpr("EXISTS({$subQuery->getQuery()})", ['ID']);

					$conditionTree->where($subFilter);
					break;

				case 'GANTT_ANCESTOR_ID':
					if (empty($val))
					{
						break;
					}

					$val = (int)$val;
					if ($val <= 0)
					{
						break;
					}

					$subQuery = TaskQueryBuilder::createQuery(
						TaskQueryBuilder::ALIAS_TASK_GANTT,
						ProjectDependenceTable::getEntity()
					);

					$subQuery->setSelect([new ExpressionField('1', '1')]);
					$subQuery->where('TASK_ID', $val);
					$subQuery->where('DIRECT', 1);
					$subQuery->where('DEPENDS_ON_ID', new SqlExpression('%s'));

					$subFilter = Query::filter();
					$subFilter->whereExpr("EXISTS({$subQuery->getQuery()})", ['ID']);

					$conditionTree->where($subFilter);
					break;

				case 'ONLY_ROOT_TASKS':
					if ($val !== 'Y')
					{
						break;
					}

					$where = $this->prepareForRootQuery($filter);
					unset($where['ONLY_ROOT_TASKS']);
					unset($where['SAME_GROUP_PARENT']);
					if (
						array_key_exists('SAME_GROUP_PARENT', $filter)
						&& $filter['SAME_GROUP_PARENT']
					)
					{
						$where['SAME_GROUP_PARENT_EX'] = 'Y';
					}

					$taskQuery = clone $this->query;
					$taskQuery
						->skipUfEscape()
						->skipTitleEscape()
						->setSelect(['ID'])
						->setWhere($where)
						->setOrder([])
						->setLimit(0)
						->setGroupBy([]);

					$subQuery = TaskQueryBuilder::build($taskQuery);
					// whereExpr() runs the whole expression through sprintf() again, so escape the built sub-SQL:
					// double every literal % (e.g. a LIKE 'prefix%' from the CRM element filter) so it survives,
					// but keep positional tokens like %1$s intact -- getQuery() leaves a live %1$s here when
					// SAME_GROUP_PARENT_EX correlates the sub-select to the outer GROUP_ID, and the outer whereExpr
					// below fills %1$s -> GROUP_ID, %2$s -> PARENT_ID.
					$subSql = $this->escapeSprintfLiteralPercent($subQuery->getQuery());

					$subFilter = Query::filter()
						->logic('or')
						->whereNull('PARENT_ID')
						->where('PARENT_ID', 0)
						->whereExpr("%2\$s NOT IN ({$subSql})", ["GROUP_ID", "PARENT_ID"]);

					$conditionTree->where($subFilter);
					break;

				case 'SUBORDINATE_TASKS':
					$subQuery = TaskQueryBuilder::createQuery(TaskQueryBuilder::ALIAS_TASK_MEMBER, MemberTable::getEntity());
					$subQuery
						->where('TASK_ID', '%s')
						->where('USER_ID', $this->behalfUserId);

					$subFieldMember = (new ExpressionField(
						"SUBORDINATE_TASKS_MEMBER_SUB",
						"EXISTS({$subQuery->getQuery()})",
						['ID']
					))->configureValueType(BooleanField::class);
					$this->registerRuntimeField("SUBORDINATE_TASKS_MEMBER_SUB", $subFieldMember);

					$subFilter = Query::filter()
						->logic('or')
						->where('CREATED_BY', $this->behalfUserId)
						->where('RESPONSIBLE_ID', $this->behalfUserId)
						->where('SUBORDINATE_TASKS_MEMBER_SUB', true);

					$subQuerySubordinate = \CTasks::GetSubordinateSql('', ['USER_ID' => $this->behalfUserId], ['USE_PLACEHOLDERS' => true]);
					if ($subQuerySubordinate)
					{
						$subFieldSubordinate = (new ExpressionField(
							"SUBORDINATE_TASKS_SUB",
							"EXISTS({$subQuerySubordinate})",
							["RESPONSIBLE_ID", "CREATED_BY", "ID"]
						))->configureValueType(BooleanField::class);
						$this->registerRuntimeField("SUBORDINATE_TASKS_SUB", $subFieldSubordinate);
						$subFilter->where('SUBORDINATE_TASKS_SUB', true);
					}

					$conditionTree->where($subFilter);

					break;

				case 'OVERDUED':
					if ($val !== 'Y')
					{
						break;
					}

					$conditionTree->where(
						Query::filter()
							->logic('and')
							->whereNotNull('CLOSED_DATE')
							->whereNotNull('DEADLINE')
							->whereColumn('DEADLINE', '<', 'CLOSED_DATE')
					);

					break;

				case 'SAME_GROUP_PARENT':
					if (
						$val !== 'Y'
						|| array_key_exists("ONLY_ROOT_TASKS", $filter)
					)
					{
						break;
					}

					$subQuery = TaskQueryBuilder::createQuery(TaskQueryBuilder::ALIAS_TASK, TaskTable::getEntity());
					$subQuery
						->where('ID', new SqlExpression('%1$s'))
						->where(
							Query::filter()
								->logic('or')
								->where('GROUP_ID', new SqlExpression('%2$s'))
								->where(
									Query::filter()
										->logic('and')
										->whereNull('GROUP_ID')
										->whereExpr('%%2$s is null', [])
								)
								->where(
									Query::filter()
										->logic('and')
										->whereNull('GROUP_ID')
										->whereExpr('%%2$s = 0', [])
								)
								->where(
									Query::filter()
										->logic('and')
										->where('GROUP_ID', 0)
										->whereExpr('%%2$s is null', [])
								)
						);

					$conditionTree->whereExpr("EXISTS({$subQuery->getQuery()})", ['PARENT_ID', 'GROUP_ID']);

					break;

				case 'SAME_GROUP_PARENT_EX':
					if ($val !== 'Y')
					{
						break;
					}

					$subFilter = Query::filter()
						->logic('OR')
						->where('GROUP_ID', new SqlExpression('%1$s'))
						->where(
							Query::filter()
								->logic('and')
								->whereNull('GROUP_ID')
								->whereExpr('%%1$s is null', [])
						)
						->where(
							Query::filter()
								->logic('and')
								->whereNull('GROUP_ID')
								->whereExpr('%%1$s = 0', [])
						)
						->where(
							Query::filter()
								->logic('and')
								->where('GROUP_ID', 0)
								->whereExpr('%%1$s is null', [])
						);

					$conditionTree->where($subFilter);

					break;

				case 'DEPARTMENT_ID':
					$subSql = \CTasks::GetDeparmentSql($val, "", [], ['USE_PLACEHOLDERS' => true]);
					$conditionTree->whereExpr("EXISTS({$subSql})", ["RESPONSIBLE_ID", "CREATED_BY", "ID"]);
					break;

				case 'CHECK_PERMISSIONS':
					break;

				case 'FAVORITE':
					$subFilter = $this->createSubfilter(TaskQueryBuilder::ALIAS_TASK_FAVORITE . ".TASK_ID", $val, $operation, self::CAST_LEFT_EXIST);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_FAVORITE);
					break;

				case 'SORTING':
					$subFilter = $this->createSubfilter(TaskQueryBuilder::ALIAS_TASK_SORT . ".TASK_ID", $val, $operation, self::CAST_LEFT_EXIST);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_SORT);
					break;

				case 'STAGES_ID':
					$subFilter = $this->createSubfilter(TaskQueryBuilder::ALIAS_TASK_STAGES . ".STAGE_ID", $val, $operation, self::CAST_NUMBER);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_STAGES);
					break;

				case self::FILTER_PERSONAL_KANBAN_UNPLANNED:
					if (
						!$val instanceof PersonalKanbanUnplannedFilter
						|| $val->newStageId <= 0
						|| !$val->ownerStageIds
						|| min($val->ownerStageIds) <= 0
						|| !in_array($val->newStageId, $val->ownerStageIds, true)
					)
					{
						throw new InvalidFilterException('Invalid personal kanban unplanned filter');
					}

					$conditionTree->where($this->createPersonalKanbanUnplannedFilter($val));
					break;

				case 'PROJECT_NEW_COMMENTS':
				case 'PROJECT_EXPIRED':
				case 'MENTIONED':
					$subQuery = TaskQueryBuilder::createQuery(TaskQueryBuilder::ALIAS_TASK_COUNTERS, CounterTable::getEntity());
					$subQuery
						->where('GROUP_ID', new SqlExpression('%1$s'))
						->where('TASK_ID', new SqlExpression('%2$s'))
						->where('USER_ID', $this->behalfUserId);

					if ($field === 'PROJECT_NEW_COMMENTS')
					{
						$typesIn = array_merge(
							[CounterDictionary::COUNTER_GROUP_COMMENTS],
							CounterDictionary::MAP_MUTED_COMMENTS
						);

						$subQuery->whereIn('TYPE', CounterDictionary::MAP_COMMENTS);
					}
					elseif ($field === 'MENTIONED')
					{
						$typesIn = [CounterDictionary::COUNTER_MENTIONED];
					}
					else
					{
						$typesIn = array_merge(
							[CounterDictionary::COUNTER_GROUP_EXPIRED],
							CounterDictionary::MAP_MUTED_EXPIRED
						);

						$subQuery->whereIn('TYPE', CounterDictionary::MAP_EXPIRED);
					}

					$subFilter = Query::filter()
						->logic('and')
						->whereNotNull(TaskQueryBuilder::ALIAS_TASK_COUNTERS . '.ID')
						->whereIn(TaskQueryBuilder::ALIAS_TASK_COUNTERS . '.TYPE', $typesIn);

					if ($field !== 'MENTIONED')
					{
						$subFilter->whereExpr("NOT EXISTS({$subQuery->getQuery()})", ["GROUP_ID", "ID"]);
					}

					$conditionTree->where($subFilter);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_COUNTERS);

					break;

				case 'WITH_COMMENT_COUNTERS':
				case 'WITH_NEW_COMMENTS':
					$types = CounterDictionary::getMapCommentsFilterCounterList();
					$conditionTree->where(
						Query::filter()
							->whereNotNull(TaskQueryBuilder::ALIAS_TASK_COUNTERS . '.ID')
							->whereIn(TaskQueryBuilder::ALIAS_TASK_COUNTERS . '.TYPE', $types)
					);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_COUNTERS);
					break;

					// tmp, probably could be removed
				case 'WITH_NEW_COMMENTS_FORUM':
					Loader::requireModule('forum');

					$notViewedCommentFilter = Query::filter()
						->logic('and')
						->whereNotNull(TaskQueryBuilder::ALIAS_TASK_VIEW . '.VIEWED_DATE')
						->whereColumn(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.POST_DATE', '>', TaskQueryBuilder::ALIAS_TASK_VIEW . '.VIEWED_DATE');

					$newCommentFilter = Query::filter()
						->logic('and')
						->whereNull(TaskQueryBuilder::ALIAS_TASK_VIEW . '.VIEWED_DATE')
						->whereColumn(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.POST_DATE', '>=', 'CREATED_DATE');

					$unreadCommentFilter = Query::filter()
						->logic('or')
						->where($notViewedCommentFilter)
						->where($newCommentFilter);

					$notExpiredOrOnboardingFilter = Query::filter()
						->logic('or')
						->whereNull(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.UF_TASK_COMMENT_TYPE')
						->whereNotIn(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.UF_TASK_COMMENT_TYPE', [Comment::TYPE_EXPIRED, Comment::TYPE_ONBOARDING_COMMENT]);

					$notMyFilter = Query::filter()
						->logic('and')
						->whereNot(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.AUTHOR_ID', $this->behalfUserId)
						->where($notExpiredOrOnboardingFilter);

					$onboardingFilter = Query::filter()
						->where(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.UF_TASK_COMMENT_TYPE', '=', Comment::TYPE_ONBOARDING_COMMENT)
						->where(TaskQueryBuilder::ALIAS_TASK_COUNTERS . '.USER_ID', '=', $this->behalfUserId);

					$systemCommentFilter = Query::filter()
						->logic('or')
						->where($notMyFilter)
						->where(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.UF_TASK_COMMENT_TYPE', Comment::TYPE_EXPIRED_SOON)
						->where($onboardingFilter);

					$subFilter = Query::filter()
						->logic('and')
						->where($unreadCommentFilter)
						->where(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.NEW_TOPIC', 'N')
						->where($systemCommentFilter);

					$startCounterDate = \COption::GetOptionString("tasks", "tasksDropCommentCounters", null);
					if ($startCounterDate)
					{
						$subFilter->where(TaskQueryBuilder::ALIAS_FORUM_MESSAGE . '.POST_DATE', '>', DateTime::tryParse($startCounterDate, 'Y-m-d H:i:s'));
					}

					$conditionTree->where($subFilter);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_FORUM_MESSAGE);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_VIEW);
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_COUNTERS);

					break;

				case 'IS_MUTED':
				case 'IS_PINNED':
				case 'IS_PINNED_IN_GROUP':

					$optionMap = [
						'IS_MUTED' => Option::MUTED,
						'IS_PINNED' => Option::PINNED,
						'IS_PINNED_IN_GROUP' => Option::PINNED_IN_GROUP,
					];

					$subQuery = TaskQueryBuilder::createQuery(TaskQueryBuilder::ALIAS_TASK_OPTION, UserOptionTable::getEntity());
					$subQuery->addSelect('TASK_ID');
					$subQuery->where('OPTION_CODE', $optionMap[$field]);
					$subQuery->where('TASK_ID', new SqlExpression('%1$s'));
					$subQuery->where('USER_ID', $this->behalfUserId);

					if ($val === 'N')
					{
						$conditionTree->whereExpr('%1$s NOT IN (' . $subQuery->getQuery() . ')', ["ID"]);
					}
					else
					{
						$conditionTree->whereExpr('%1$s IN (' . $subQuery->getQuery() . ')', ["ID"]);
					}

					break;

				case 'SCRUM_TASKS':
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_SCRUM_ITEM_B);
					break;

				case 'STORY_POINTS':
					if ($val === 'Y')
					{
						$subSql = "NULLIF(%s, '') IS NOT NULL";
					}
					else
					{
						$subSql = "NULLIF(%s, '') IS NULL";
					}

					$conditionTree->whereExpr($subSql, [TaskQueryBuilder::ALIAS_SCRUM_ITEM_C . ".STORY_POINTS"]);

					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_SCRUM_ITEM_C);
					break;

				case 'EPIC':
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_SCRUM_ITEM_D);
					break;

				case 'SCENARIO_NAME':
					$filter = $this->query->getWhere();
					$scenario = $filter['SCENARIO_NAME'] ?? null;

					if ($scenario === null)
					{
						break;
					}

					$scenarios = is_array($scenario) ? $scenario : [$scenario];

					$scenarios = Container::getInstance()->getScenarioService()->filterValid($scenarios);
					if (empty($scenarios))
					{
						break;
					}

					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_SCENARIO);

					$conditionTree->whereIn(TaskQueryBuilder::ALIAS_TASK_SCENARIO . '.SCENARIO', $scenarios);

					break;

				case 'IM_CHAT_ID':
				case 'IM_CHAT_CHAT_ID':
					if (!Loader::includeModule('im'))
					{
						break;
					}
					$fieldMap = [
						'IM_CHAT_ID' => TaskQueryBuilder::ALIAS_CHAT_TASK . '.ID',
						'IM_CHAT_CHAT_ID' => TaskQueryBuilder::ALIAS_CHAT_TASK . '.CHAT_ID',
					];
					$subFilter = $this->createSubfilter($fieldMap[$field], $val, $operation, self::CAST_NUMBER);
					if (!$subFilter)
					{
						break;
					}
					$this->registerRuntimeField(TaskQueryBuilder::ALIAS_CHAT_TASK);
					$conditionTree->where($subFilter);
					break;

				// internal translation layer; field registration is feature-gated, so no flag check here is safe
				case 'CRM_ITEM':
					$subFilter = $this->buildCrmItemFilter(
						$val,
						$helper,
						$operation === self::OPERATION_NOT,
					);
					if ($subFilter)
					{
						$conditionTree->where($subFilter);
					}
					break;

				default:
					if (preg_match('/^UF_/', $field))
					{
						$conditions = $this->translateUfFilter($field, $operation, $val, $this->query->needUfEscape());
						if (empty($conditions))
						{
							break;
						}
						$subFilter = Query::filter();
						if (count($conditions) > 1)
						{
							$subFilter->logic('or');
						}
						foreach ($conditions as $condition)
						{
							$subFilter->addCondition($condition);
						}
						$conditionTree->where($subFilter);
					}
			}
		}

		if (!empty($dateFiltersToWrap))
		{
			$conditionTree->where($this->wrapDateFilters($dateFiltersToWrap));
		}

		if (!$conditionTree->hasConditions())
		{
			return null;
		}

		$conditions = $conditionTree->getConditions();
		if (
			$logicOr
			&& count($conditions) < $filterCount
		)
		{
			// we've got OR logic and one or more empty filters
			return null;
		}

		return $conditionTree;
	}

	private function createPersonalKanbanUnplannedFilter(
		PersonalKanbanUnplannedFilter $filter
	): ConditionTree
	{
		$linkedToNew = TaskQueryBuilder::createQuery(
			'PKUN_NEW',
			TaskStageTable::getEntity()
		);
		$linkedToNew
			->setSelect(['ID'])
			->where('TASK_ID', new SqlExpression('%1$s'))
			->where('STAGE_ID', $filter->newStageId)
		;

		$linkedToAny = TaskQueryBuilder::createQuery(
			'PKUN_ANY',
			TaskStageTable::getEntity()
		);
		$linkedToAny
			->setSelect(['ID'])
			->where('TASK_ID', new SqlExpression('%1$s'))
			->whereIn('STAGE_ID', $filter->ownerStageIds)
		;

		return Query::filter()
			->logic('or')
			->whereExpr("EXISTS({$linkedToNew->getQuery()})", ['ID'])
			->whereExpr("NOT EXISTS({$linkedToAny->getQuery()})", ['ID'])
		;
	}

	/**
	 * @param string|ExpressionField $field
	 * @param string|integer|array $values
	 * @param string $operation
	 * @param string $cast
	 * @return ConditionTree|null
	 */
	private function createSubfilter($field, $values, string $operation, string $cast): ?ConditionTree
	{
		if (!is_array($values))
		{
			$values = [$values];
		}
		$values = array_unique(array_values($values));

		if (count($values) === 0)
		{
			return null;
		}

		$filter = Query::filter();
		if ($operation !== self::OPERATION_NOT)
		{
			$filter->logic('or');
		}

		$condition = self::OPERATION_EQUAL;
		if (
			in_array(
				$operation,
				[
					self::OPERATION_GREAT,
					self::OPERATION_GREAT_EQ,
					self::OPERATION_LESS_EQ,
					self::OPERATION_LESS,
					self::OPERATION_NOT_EQUAL,
					self::OPERATION_IN
				]
			)
		)
		{
			$condition = $operation;
		}

		if (
			$operation === self::OPERATION_IN
			|| (
				$cast === self::CAST_NUMBER
				&& count($values) > 1
			)
		)
		{
			$values = array_unique(array_map('intval', $values));
			if ($operation === self::OPERATION_NOT)
			{
				$filter->whereNotIn($field, $values);
			}
			else
			{
				$filter->whereIn($field, $values);
			}
			return $filter;
		}

		foreach ($values as $key => $value)
		{
			if (
				$cast === self::CAST_NUMBER
				&& !$value
			)
			{
				$value = 0;
			}

			if (
				!(
					$value === 0
					|| $value <> ''
					|| $value === false
				)
			)
			{
				$allowEmptyCastTypes = [
					self::CAST_NULL_OR_ZERO,
					self::CAST_DATE,
					self::CAST_LEFT_EXIST,
				];

				if (!in_array($cast, $allowEmptyCastTypes, true))
				{
					continue;
				}
			}

			switch ($cast)
			{
				case self::CAST_NUMBER:
					if ($values[$key] === false || !strlen($value))
					{
						($operation === self::OPERATION_NOT)
							? $filter->whereNotNull($field)
							: $filter->whereNull($field);
						break;
					}

					if ($operation === self::OPERATION_NOT)
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->whereNot(
									Query::filter()
										->where($field, $condition, floatval($value))
								)
						);
					}
					else
					{
						$filter->where($field, $condition, floatval($value));
					}
					break;

				case self::CAST_NUMBER_WO_NULLS:
					if (!is_integer($value))
					{
						$value = floatval($value);
					}

					if ($operation === self::OPERATION_NOT)
					{
						$filter->whereNot(
							Query::filter()
								->where($field, $condition, $value)
						);
					}
					else
					{
						$filter->where($field, $condition, $value);
					}
					break;

				case self::CAST_REFERENCE:
					$value = trim($value);
					if (!preg_match('#^[a-z0-9_]+(\.{1}[a-z0-9_]+)*$#i', $value))
					{
						throw new InvalidFilterException();
					}
					if ($operation === self::OPERATION_DEFAULT)
					{
						$filter->whereColumn($field, '=', $value);
					}
					elseif ($operation === self::OPERATION_NOT)
					{
						$filter->whereColumn($field, '!=', $value);
					}
					elseif ($operation === self::OPERATION_LESS)
					{
						$filter->whereColumn($field, '<', $value);
					}
					elseif ($operation === self::OPERATION_GREAT)
					{
						$filter->whereColumn($field, '>', $value);
					}
					else
					{
						throw new InvalidFilterException();
					}
					break;

				case self::CAST_NULL_OR_ZERO:
					if ($operation === self::OPERATION_NOT)
					{
						$filter->where(
							Query::filter()
								->logic('and')
								->whereNotNull($field)
								->where($field, '!=', 0)
						);
					}
					else
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->where($field, 0)
						);
					}
					break;

				case self::CAST_STRING:
					if (
						$operation === self::OPERATION_ASK
						|| $operation === self::OPERATION_LIKE
					)
					{
						$filter->whereLike($field, '%' . $value . '%');
					}
					elseif ($operation === self::OPERATION_NOT_LIKE)
					{
						$filter->whereNotLike($field, '%' . $value . '%');
					}
					elseif ($operation === self::OPERATION_MATCH_LIKE)
					{
						$filter->where([
							[self::OPERATION_MATCH_LIKE . $field, $value]
						]);
					}
					elseif (empty($value))
					{
						$subFilter = Query::filter()
							->logic('or')
							->whereNull($field)
							->where(Query::expr()->length($field), '<=', 0);

						($operation === self::OPERATION_NOT)
							? $filter->whereNot($subFilter)
							: $filter->where($subFilter);
					}
					elseif (
						$condition === self::OPERATION_EQUAL
						&& $operation === self::OPERATION_NOT
					)
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->whereNotLike($field, '%' . $value . '%')
						);
					}
					elseif (
						$condition === self::OPERATION_EQUAL
						&& $operation === self::OPERATION_EQUAL
					)
					{
						$filter->where($field, $value);
					}
					elseif ($condition === self::OPERATION_EQUAL)
					{
						$filter->whereLike($field, '%' . $value . '%');
					}
					elseif ($operation === self::OPERATION_NOT)
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->whereNot($field, $condition, $value)
						);
					}
					else
					{
						$filter->where($field, $condition, $value);
					}
					break;

				case self::CAST_FULLTEXT:
					if (
						$operation === self::OPERATION_MATCH_EQ
						|| $operation === self::OPERATION_MATCH
					)
					{
						$filter->whereMatch($field, $value);
					}
					elseif ($operation === self::OPERATION_MATCH_LIKE)
					{
						$filter->where([
							[self::OPERATION_MATCH_LIKE . $field, $value]
						]);
					}
					elseif (
						$operation === self::OPERATION_ASK
						|| $operation === self::OPERATION_LIKE
					)
					{
						if (
							$value === 0
							|| $value <> ''
						)
						{
							$filter->whereLike($field, '%' . $value . '%');
						}
					}
					elseif ($operation === self::OPERATION_NOT_LIKE)
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->whereNotLike($field, '%' . $value . '%')
						);
					}
					elseif (empty($value))
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->where(Query::expr()->length($field), '=', 0)
						);
					}
					elseif (
						$condition === '='
						&& $operation === self::OPERATION_NOT
					)
					{
						$filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->whereNotLike($field, '%' . $value . '%')
						);
					}
					elseif (
						$condition === '='
						&& $operation !== self::OPERATION_EQUAL
						&& $operation !== self::OPERATION_NOT_EQUAL
					)
					{
						$filter->whereLike($field, '%' . $value . '%');
					}
					else
					{
						$filter->where($field, $condition, $value);
					}
					break;

				case self::CAST_STRING_EQ:
					if (empty($value))
					{
						$subFilter = Query::filter()
							->logic('or')
							->whereNull($field)
							->where(Query::expr()->length($field), '<=', 0);
						($operation === self::OPERATION_NOT)
							? $filter->whereNot($subFilter)
							: $filter->where($subFilter);
					}
					else
					{
						$subFilter = Query::filter()
							->where($field, $condition, $value);
						($operation === self::OPERATION_NOT)
							? $filter->where(
							Query::filter()
								->logic('or')
								->whereNull($field)
								->whereNot($subFilter)
						)
							: $filter->where($subFilter);
					}
					break;

				// the column counters of the «Сроки» view repeat this branch for the DEADLINE condition of
				// a stage: the emptiness taken for "no date" and the conversion of a string value below.
				// A change here has to be mirrored in \Bitrix\Tasks\Kanban\StageCounterExpression, or the
				// numbers above the columns start disagreeing with their contents (Mantis 198415)
				case self::CAST_DATE:
				case self::CAST_DATE_STRING:
					if (empty($value))
					{
						($operation === self::OPERATION_NOT)
							? $filter->whereNotNull($field)
							: $filter->whereNull($field);
						break;
					}

					$entityFields = (TaskTable::getEntity())->getFields();
					if (
						is_string($field)
						&& array_key_exists($field, $entityFields)
						&&
						(
							is_a($entityFields[$field], DateTimeField::class)
							|| is_a($entityFields[$field], \Bitrix\Main\ORM\Fields\DatetimeField::class)
						)
						&& is_string($value)
					)
					{
						$value = DateTime::createFromUserTime($value);
					}
					elseif (
						is_string($field)
						&& array_key_exists($field, $entityFields)
						&& is_a($entityFields[$field], DateField::class)
						&& is_string($value)
					)
					{
						$value = new Date($value);
					}
					elseif (is_string($value))
					{
						$value = DateTime::createFromUserTime($value)->format('Y-m-d H:i:s');
					}

					if (
						$cast === self::CAST_DATE_STRING
						&& $value instanceof \Bitrix\Tasks\Util\Type\DateTime
					)
					{
						$value = $value->format('Y-m-d H:i:s');
					}

					$subFilter = Query::filter()
						->where($field, $condition, $value);
					($operation === self::OPERATION_NOT)
						? $filter->where(
						Query::filter()
							->logic('or')
							->whereNull($field)
							->whereNot($subFilter)
					)
						: $filter->where($subFilter);

					break;

				case self::CAST_LEFT_EXIST:
					if ($condition !== '=')
					{
						throw new InvalidFilterException();
					}

					if (
						(
							$value === 'Y'
							&& $operation !== self::OPERATION_NOT
						)
						||
						(
							$value === 'N'
							&& $operation === self::OPERATION_NOT
						)
					)
					{
						$filter->whereNotNull($field);
					}
					else
					{
						$filter->whereNull($field);
					}
					break;
			}
		}

		return $filter;
	}

	/**
	 * @param $filter
	 * @return bool
	 */
	private function containCompletedStatus($filter): bool
	{
		$filterValues = $this->getFilteredFields($filter);
		foreach ($filterValues as $filterValue)
		{
			if (
				!is_array($filterValue)
				|| !array_key_exists('REAL_STATUS', $filterValue)
			)
			{
				continue;
			}

			if (!is_array($filterValue['REAL_STATUS']))
			{
				$filterValue['REAL_STATUS'] = [$filterValue['REAL_STATUS']];
			}

			foreach ($filterValue['REAL_STATUS'] as $realStatus)
			{
				if ($realStatus == EntityForm::STATE_COMPLETED_IN_ACTIVE_SPRINT)
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param $filter
	 * @return array
	 */
	private function getFilteredFields($filter): array
	{
		$filteredFields = [];
		if (!is_array($filter))
		{
			return $filteredFields;
		}

		foreach ($filter as $key => $value)
		{
			if (
				$key === '::LOGIC'
				|| $key === '::MARKERS'
			)
			{
				continue;
			}

			if ($this->isSubFilter($key))
			{
				$filteredFields = array_merge($filteredFields, $this->getFilteredFields($value));
				continue;
			}

			$operation = $this->parseOperation($key);
			if ($operation !== self::OPERATION_DEFAULT)
			{
				$field = mb_substr($key, mb_strlen($operation));
			}
			else
			{
				$field = $key;
			}

			if (!empty($field))
			{
				$filteredFields[] = $field;
			}
		}

		return $filteredFields;
	}

	/**
	 * @param $key
	 * @return bool
	 */
	private function isSubFilter($key): bool
	{
		return
			is_numeric($key)
			|| (mb_substr((string)$key, 0, 12) === '::SUBFILTER-');
	}

	/**
	 * @param $values
	 * @return mixed
	 */
	private function removeStatusForActiveSprint($values)
	{
		if (is_array($values))
		{
			foreach ($values as $key => $value)
			{
				if ($value === EntityForm::STATE_COMPLETED_IN_ACTIVE_SPRINT)
				{
					unset($values[$key]);
				}
			}
		}

		return $values;
	}

	/**
	 * @param string $key
	 * @return string
	 */
	private function parseOperation(string $key): string
	{
		$operations = [
			self::OPERATION_EQUAL, // I
			self::OPERATION_NOT_EQUAL, // NI
			self::OPERATION_LIKE, // S
			self::OPERATION_NOT_LIKE, // NS
			self::OPERATION_ASK, // ?
			self::OPERATION_GREAT_LESS, // B
			self::OPERATION_MATCH_EQ, // FTI
			self::OPERATION_MATCH_LIKE, // FTL
			self::OPERATION_MATCH, // FT
			self::OPERATION_NOT_NULL, // NB
			self::OPERATION_GREAT_EQ, // GE
			self::OPERATION_GREAT, // G
			self::OPERATION_LESS_EQ, // LE
			self::OPERATION_LESS, // L
			self::OPERATION_NOT, // N
			self::OPERATION_IN, // N
		];

		foreach ($operations as $prefix)
		{
			if (!preg_match('/^' . preg_quote($prefix) . '/', $key))
			{
				continue;
			}
			return $prefix;
		}

		if (preg_match('/^' . preg_quote(self::OPERATION_LEGACY) . '/', $key))
		{
			$arManifest = \CTaskFilterCtrl::getManifest();
			$arOperationsMap = $arManifest['Operations map'];

			foreach ($arOperationsMap as $operationCode => $operationPrefix)
			{
				$pattern = '/^' . preg_quote($operationPrefix) . '[A-Za-z]/';
				if (preg_match($pattern, $key))
				{
					return self::OPERATION_LEGACY . $operationCode;
				}
			}
		}

		return self::OPERATION_DEFAULT;
	}

	/**
	 * @param string $key
	 * @param $val
	 * @return ConditionTree
	 */
	private function translateFilterTs(string $key, $val): ?ConditionTree
	{
		$timestamp = time();

		if (!\CTimeZone::enabled())
		{
			\CTimeZone::enable();
		}

		$tzOffset = \CTimeZone::getOffset();
		$timestamp += $tzOffset;

		if (!\CTimeZone::enabled())
		{
			\CTimeZone::disable();
		}

		$filter = [
			'::LOGIC' => 'AND'
		];
		$key = ltrim($key);

		$operation = $this->parseOperation($key);
		if (mb_substr($operation, 0, 1) === self::OPERATION_LEGACY)
		{
			$operationCode = (int)mb_substr($operation, 1);

			$arManifest = \CTaskFilterCtrl::getManifest();
			$arOperationsMap = $arManifest['Operations map'];
			$operationPrefix = $arOperationsMap[$operationCode];
			$fieldName = mb_substr($key, mb_strlen($operationPrefix) + 5, -3); // Cutoff operation, prefix "META:" and suffix "_TS"
		}
		else
		{
			$fieldName = mb_substr($key, 0, mb_strlen($key) - 3);
			if ($operation !== self::OPERATION_DEFAULT)
			{
				$fieldName = mb_substr($fieldName, mb_strlen($operation));
			}

			switch ($operation)
			{
				case self::OPERATION_LESS:
					$operationCode = \CTaskFilterCtrl::OP_STRICTLY_LESS;
					break;

				case self::OPERATION_GREAT:
					$operationCode = \CTaskFilterCtrl::OP_STRICTLY_GREATER;
					break;

				case self::OPERATION_LESS_EQ:
					$operationCode = \CTaskFilterCtrl::OP_LESS_OR_EQUAL;
					break;

				case self::OPERATION_GREAT_EQ:
					$operationCode = \CTaskFilterCtrl::OP_GREATER_OR_EQUAL;
					break;

				case self::OPERATION_NOT_EQUAL:
					$operationCode = \CTaskFilterCtrl::OP_NOT_EQUAL;
					break;

				case self::OPERATION_DEFAULT:
				case self::OPERATION_EQUAL:
					$operationCode = \CTaskFilterCtrl::OP_EQUAL;
					break;

				default:
					return null;
			}
		}

		if (
			$operationCode !== \CTaskFilterCtrl::OP_DATE_NEXT_DAYS
			&& $operationCode !== \CTaskFilterCtrl::OP_DATE_LAST_DAYS
		)
		{
			$val += $tzOffset;
		}

		$dateFinish = null;
		$operationB = null;
		$ts2 = null;
		$weekDay = date('N');

		switch ($operationCode)
		{
			case \CTaskFilterCtrl::OP_DATE_TODAY:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $ts2 = $timestamp;
				break;

			case \CTaskFilterCtrl::OP_DATE_YESTERDAY:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $ts2 = $timestamp - 86400;
				break;

			case \CTaskFilterCtrl::OP_DATE_TOMORROW:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $ts2 = $timestamp + 86400;
				break;

			case \CTaskFilterCtrl::OP_DATE_CUR_WEEK:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $timestamp - ($weekDay - 1) * 86400;
				$ts2 = $timestamp + (7 - $weekDay) * 86400;
				break;

			case \CTaskFilterCtrl::OP_DATE_PREV_WEEK:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $timestamp - ($weekDay - 1 + 7) * 86400;
				$ts2 = $timestamp - $weekDay * 86400;
				break;

			case \CTaskFilterCtrl::OP_DATE_NEXT_WEEK:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $timestamp + (7 - $weekDay + 1) * 86400;
				$ts2 = $timestamp + (7 - $weekDay + 7) * 86400;
				break;

			case \CTaskFilterCtrl::OP_DATE_CUR_MONTH:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = mktime(0, 0, 0, date('n', $timestamp), 1, date('Y', $timestamp));
				$ts2 = mktime(23, 59, 59, date('n', $timestamp) + 1, 0, date('Y', $timestamp));
				break;

			case \CTaskFilterCtrl::OP_DATE_PREV_MONTH:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = mktime(0, 0, 0, date('n', $timestamp) - 1, 1, date('Y', $timestamp));
				$ts2 = mktime(23, 59, 59, date('n', $timestamp), 0, date('Y', $timestamp));
				break;

			case \CTaskFilterCtrl::OP_DATE_NEXT_MONTH:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = mktime(0, 0, 0, date('n', $timestamp) + 1, 1, date('Y', $timestamp));
				$ts2 = mktime(23, 59, 59, date('n', $timestamp) + 2, 0, date('Y', $timestamp));
				break;

			case \CTaskFilterCtrl::OP_DATE_LAST_DAYS:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $timestamp - ((int)$val) * 86400; // val in days
				$ts2 = $timestamp;
				break;

			case \CTaskFilterCtrl::OP_DATE_NEXT_DAYS:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = $timestamp;
				$ts2 = $timestamp + ((int)$val) * 86400; // val in days
				break;

			case \CTaskFilterCtrl::OP_EQUAL:
				$operationA = self::OPERATION_GREAT_EQ;
				$operationB = self::OPERATION_LESS_EQ;
				$ts1 = mktime(0, 0, 0, date('n', $val), date('j', $val), date('Y', $val));
				$ts2 = mktime(23, 59, 59, date('n', $val), date('j', $val), date('Y', $val));
				break;

			case \CTaskFilterCtrl::OP_LESS_OR_EQUAL:
				$operationA = self::OPERATION_LESS_EQ;
				$ts1 = $val;
				break;

			case \CTaskFilterCtrl::OP_GREATER_OR_EQUAL:
				$operationA = self::OPERATION_GREAT_EQ;
				$ts1 = $val;
				break;

			case \CTaskFilterCtrl::OP_NOT_EQUAL:
				$operationA = self::OPERATION_LESS;
				$operationB = self::OPERATION_GREAT;
				$ts1 = mktime(0, 0, 0, date('n', $val), date('j', $val), date('Y', $val));
				$ts2 = mktime(23, 59, 59, date('n', $val), date('j', $val), date('Y', $val));
				break;

			case \CTaskFilterCtrl::OP_STRICTLY_LESS:
				$operationA = self::OPERATION_LESS;
				$ts1 = $val;
				break;

			case \CTaskFilterCtrl::OP_STRICTLY_GREATER:
				$operationA = self::OPERATION_GREAT;
				$ts1 = $val;
				break;

			default:
				return null;
		}

		$dateStart = ConvertTimeStamp(mktime(0, 0, 0, date('n', $ts1), date('j', $ts1), date('Y', $ts1)), 'FULL');
		if ($ts2)
		{
			$dateFinish = ConvertTimeStamp(mktime(23, 59, 59, date('n', $ts2), date('j', $ts2), date('Y', $ts2)), 'FULL');
		}

		if ($dateStart)
		{
			$arrayKey = $operationA . $fieldName;
			while (isset($filter[$arrayKey]))
			{
				$arrayKey = ' ' . $arrayKey;
			}

			$filter[$arrayKey] = $dateStart;
		}

		if (
			$operationB
			&& $dateFinish
		)
		{
			$arrayKey = $operationB . $fieldName;
			while (isset($filter[$arrayKey]))
			{
				$arrayKey = ' ' . $arrayKey;
			}

			$filter[$arrayKey] = $dateFinish;
		}

		return $this->translateFilter($filter);
	}

	/**
	 * @param array $filter
	 * @return $this
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function optimizeFilter(array $filter): self
	{
		// get rid of ::SUBFILTER-ROOT if can
		if (
			array_key_exists('::SUBFILTER-ROOT', $filter)
			&& count($filter) === 1
		)
		{
			if ($filter['::LOGIC'] != 'OR')
			{
				// we have only one element in the root, and logic is not "OR". then we could remove subfilter-root
				$filter = $filter['::SUBFILTER-ROOT'];
			}
		}

		// we can optimize only if there is no "or-logic"
		if (
			(
				isset($filter['::LOGIC'])
				&& $filter['::LOGIC'] === 'OR'
			) || (
				isset($filter['LOGIC'])
				&& $filter['LOGIC'] === 'OR'
			)
		)
		{
			return $this;
		}

		$join = Join::on('this.ID', 'ref.TASK_ID');

		// MEMBER
		if (
			array_key_exists('MEMBER', $filter)
			||
			(
				isset($filter[self::FILTER_ROLE_KEY])
				&& array_key_exists('MEMBER', $filter[self::FILTER_ROLE_KEY])
			)
		)
		{
			if (array_key_exists('MEMBER', $filter))
			{
				$member = intval($filter['MEMBER']);
				unset($filter['MEMBER']);
			}
			else
			{
				$member = intval($filter[self::FILTER_ROLE_KEY]['MEMBER']);
				unset($filter[self::FILTER_ROLE_KEY]);
			}

			$join->where('ref.USER_ID', $member);
		}
		// DOER
		elseif (array_key_exists('DOER', $filter))
		{
			$doer = intval($filter['DOER']);
			unset($filter['DOER']);

			$join
				->where('ref.USER_ID', $doer)
				->whereIn('ref.TYPE', [MemberTable::MEMBER_TYPE_RESPONSIBLE, MemberTable::MEMBER_TYPE_ACCOMPLICE]);
		}
		// RESPONSIBLE
		elseif (
			isset($filter[self::FILTER_ROLE_KEY])
			&& array_key_exists('=RESPONSIBLE_ID', $filter[self::FILTER_ROLE_KEY])
		)
		{
			$responsible = (int)$filter[self::FILTER_ROLE_KEY]['=RESPONSIBLE_ID'];
			unset($filter[self::FILTER_ROLE_KEY]);

			$join
				->where('ref.USER_ID', $responsible)
				->where('ref.TYPE', MemberTable::MEMBER_TYPE_RESPONSIBLE);
		}
		// CREATOR
		elseif (
			isset($filter[self::FILTER_ROLE_KEY])
			&& array_key_exists('=CREATED_BY', $filter[self::FILTER_ROLE_KEY])
		)
		{
			$creator = (int)$filter[self::FILTER_ROLE_KEY]['=CREATED_BY'];
			unset($filter[self::FILTER_ROLE_KEY]['=CREATED_BY']);

			if (!empty($filter[self::FILTER_ROLE_KEY]))
			{
				$filter += $filter[self::FILTER_ROLE_KEY];
			}
			unset($filter[self::FILTER_ROLE_KEY]);

			$join
				->where('ref.USER_ID', $creator)
				->where('ref.TYPE', MemberTable::MEMBER_TYPE_ORIGINATOR);
		}
		// ACCOMPLICE
		elseif (
			array_key_exists('ACCOMPLICE', $filter)
			||
			(
				isset($filter[self::FILTER_ROLE_KEY])
				&& array_key_exists('=ACCOMPLICE', $filter[self::FILTER_ROLE_KEY])
			)
		)
		{
			if (array_key_exists('ACCOMPLICE', $filter))
			{
				if (!is_array($filter['ACCOMPLICE'])) // we have single value, not array which will cause "in ()" instead of =
				{
					$accomplice = intval($filter['ACCOMPLICE']);
					unset($filter['ACCOMPLICE']);

					$join
						->where('ref.USER_ID', $accomplice)
						->where('ref.TYPE', MemberTable::MEMBER_TYPE_ACCOMPLICE);
				}
			}
			elseif (!is_array($filter[self::FILTER_ROLE_KEY]['=ACCOMPLICE']))
			{
				$accomplice = intval($filter[self::FILTER_ROLE_KEY]['=ACCOMPLICE']);
				unset($filter[self::FILTER_ROLE_KEY]);

				$join
					->where('ref.USER_ID', $accomplice)
					->where('ref.TYPE', MemberTable::MEMBER_TYPE_ACCOMPLICE);
			}
		}
		// AUDITOR
		elseif (
			array_key_exists('AUDITOR', $filter)
			||
			(
				isset($filter[self::FILTER_ROLE_KEY])
				&& array_key_exists('=AUDITOR', $filter[self::FILTER_ROLE_KEY])
			)
		)
		{
			if (array_key_exists('AUDITOR', $filter))
			{
				if (!is_array($filter['AUDITOR'])) // we have single value, not array which will cause "in ()" instead of =
				{
					$auditor = intval($filter['AUDITOR']);
					unset($filter['AUDITOR']);

					$join
						->where('ref.USER_ID', $auditor)
						->where('ref.TYPE', MemberTable::MEMBER_TYPE_AUDITOR);
				}
			}
			elseif (!is_array($filter[self::FILTER_ROLE_KEY]['=AUDITOR']))
			{
				$auditor = intval($filter[self::FILTER_ROLE_KEY]['=AUDITOR']);
				unset($filter[self::FILTER_ROLE_KEY]);

				$join
					->where('ref.USER_ID', $auditor)
					->where('ref.TYPE', MemberTable::MEMBER_TYPE_AUDITOR);
			}
		}
		else
		{
			return $this;
		}

		$this->registerRuntimeField(
			TaskQueryBuilder::ALIAS_TASK_MEMBER,
			(new ReferenceField(
				TaskQueryBuilder::ALIAS_TASK_MEMBER,
				MemberTable::getEntity(),
				$join
			))->configureJoinType('inner')
		);

		return $this;
	}

	/**
	 * @param string $alias
	 * @param ReferenceField|ExpressionField|null $field
	 * @return void
	 */
	private function registerRuntimeField(string $alias, $field = null): void
	{
		if (
			array_key_exists($alias, $this->runtimeFields)
			&& empty($field)
		)
		{
			return;
		}
		$this->runtimeFields[$alias] = $field;
	}

	/**
	 * "Regular task" scope (ALG-03, SC-S-011). Regularity means "a repeat template exists", NOT
	 * the mutable b_tasks.REPLICATE flag: pausing a repeat flips REPLICATE to 'N' on the source task,
	 * yet the task stays regular because its non-zombie template survives. We mirror
	 * TemplateRepository::getByTaskId() - the canonical "regular template of a task" lookup - through
	 * a correlated EXISTS on the source template (TASK_ID + ZOMBIE='N'). "With repeats" (Y) = a forked
	 * instance OR a non-zombie source template exists; "Without repeats" (N) = its NULL-safe negation
	 * (FORKED is nullable, so a plain NOT would drop rows with NULL FORKED). The pause/active axis lives
	 * in the separate "Active repeat" (REPLICATE) field.
	 *
	 * Perf (H3): the source branch is a correlated EXISTS instead of a `TPLS.ID IS (NOT) NULL` predicate
	 * over a LEFT JOIN. The old OR-between-a-joined-column-and-a-base-column forced a full base scan plus
	 * `Using temporary` for the DISTINCT dedup of the join fanout. EXISTS lets each branch hit its own
	 * index (`b_tasks_template.TASK_ID` for the source template, `ix_b_tasks_forked_created_date` for
	 * the fork) and removes the join-driven `Using temporary`. The result set is byte-for-byte identical
	 * to the previous join form (verified on the stand).
	 */
	private function createRegularityScopeSubfilter(string $value): ConditionTree
	{
		if ($value === 'N')
		{
			return Query::filter()
				->whereExpr('NOT EXISTS(' . $this->createSourceTemplateExistsSubquery() . ')', ['ID'])
				->where(
					Query::filter()
						->logic('or')
						->whereNull('FORKED_BY_TEMPLATE_ID')
						->where('FORKED_BY_TEMPLATE_ID', '<=', 0)
				);
		}

		return Query::filter()
			->logic('or')
			->whereExpr('EXISTS(' . $this->createSourceTemplateExistsSubquery() . ')', ['ID'])
			->where('FORKED_BY_TEMPLATE_ID', '>', 0);
	}

	/**
	 * Correlated subquery SQL for "a non-zombie source template of this task exists", mirroring
	 * TemplateRepository::getByTaskId(). The single `%s` placeholder is bound by whereExpr() to the
	 * outer task's ID column. NOT EXISTS over the same SQL is NULL-safe (no join, so no NULL rows to
	 * drop), preserving the exact negation semantics the previous whereNull(TPLS.ID) branch relied on.
	 */
	private function createSourceTemplateExistsSubquery(): string
	{
		$subQuery = TaskQueryBuilder::createQuery(
			TaskQueryBuilder::ALIAS_TASK_TEMPLATE_SRC,
			TemplateTable::getEntity()
		);
		$subQuery->setSelect([new ExpressionField('1', '1')]);
		$subQuery->where('TASK_ID', new SqlExpression('%s'));
		$subQuery->where('ZOMBIE', 'N');

		return $subQuery->getQuery();
	}

	/**
	 * "Active repeat" scope (SC-S-011). "Active" means the repeat behind the task is currently
	 * running (not paused). A source task carries the flag itself (b_tasks.REPLICATE), but a forked
	 * instance always has REPLICATE='N' - its active state lives on the parent template
	 * (FORKED_BY_TEMPLATE_ID -> template.REPLICATE). So "Yes" (Y) = an active source OR an instance of a
	 * non-zombie active template; "No" (N) = its NULL-safe negation (the instance join is nullable,
	 * so a plain NOT would drop non-instance rows).
	 */
	private function createActiveReplicationSubfilter(string $value): ConditionTree
	{
		$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_TEMPLATE_INST);
		$instanceReplicate = TaskQueryBuilder::ALIAS_TASK_TEMPLATE_INST . '.REPLICATE';
		$instanceZombie = TaskQueryBuilder::ALIAS_TASK_TEMPLATE_INST . '.ZOMBIE';

		if ($value === 'N')
		{
			return Query::filter()
				->where('REPLICATE', 'N')
				->where(
					Query::filter()
						->logic('or')
						->whereNull($instanceReplicate)
						->where($instanceReplicate, 'N')
						->where($instanceZombie, 'Y')
				);
		}

		return Query::filter()
			->logic('or')
			->where('REPLICATE', 'Y')
			->where(
				Query::filter()
					->where($instanceReplicate, 'Y')
					->where($instanceZombie, 'N')
			);
	}

	/**
	 * "Regularity type" (ALG-03). The type is resolved via two b_tasks_template joins (instance
	 * link + source link) with instance priority. The regular predicate is applied first and is
	 * mandatory: without it a schedule-type (0) match would classify every non-regular row as schedule.
	 *
	 * Perf (H2): the resolved type used to be `COALESCE(inst.REPLICATE_TYPE, src.REPLICATE_TYPE, 0)`
	 * wrapped in an ExpressionField, then compared to :type. COALESCE over columns is non-sargable - it
	 * blocks any index on those columns. We replace it with an explicit disjunction that reproduces the
	 * exact COALESCE priority and NULL semantics but compares the raw columns directly:
	 *   inst.REPLICATE_TYPE = :type                                                    (instance wins)
	 *   OR (inst.REPLICATE_TYPE IS NULL AND src.REPLICATE_TYPE = :type)                (fall through to src)
	 *   OR (inst.REPLICATE_TYPE IS NULL AND src.REPLICATE_TYPE IS NULL AND :type = 0)  (COALESCE default 0)
	 * The gate on the fall-through branches is `inst.REPLICATE_TYPE IS NULL` (not `inst.ID IS NULL`),
	 * matching COALESCE, which skips inst whenever inst.REPLICATE_TYPE is NULL even if the instance row
	 * exists. Result sets are identical to the old COALESCE form for every type value (verified on the
	 * stand). The last branch is a constant PHP-side comparison, so it collapses to a no-op for :type != 0.
	 */
	private function applyRegularityTypeFilter(ConditionTree $conditionTree, int $type): void
	{
		$conditionTree->where($this->createRegularityScopeSubfilter('Y'));

		$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_TEMPLATE_INST);
		$this->registerRuntimeField(TaskQueryBuilder::ALIAS_TASK_TEMPLATE_SRC);

		$instanceType = TaskQueryBuilder::ALIAS_TASK_TEMPLATE_INST . '.REPLICATE_TYPE';
		$sourceType = TaskQueryBuilder::ALIAS_TASK_TEMPLATE_SRC . '.REPLICATE_TYPE';

		$typeFilter = Query::filter()
			->logic('or')
			->where($instanceType, $type)
			->where(
				Query::filter()
					->whereNull($instanceType)
					->where($sourceType, $type)
			);

		if ($type === 0)
		{
			$typeFilter->where(
				Query::filter()
					->whereNull($instanceType)
					->whereNull($sourceType)
			);
		}

		$conditionTree->where($typeFilter);
	}

	/**
	 * @throws InvalidFilterException
	 * @throws ObjectException
	 */
	private function translateUfFilter(string $field, string $operation, $fieldValues, bool $needEscape = true): array
	{
		$conditions = [];
		$userField = TasksUFManager::getInstance()->get($field);
		if (is_null($userField))
		{
			return $conditions;
		}

		if (!is_array($fieldValues))
		{
			$fieldValues = [$fieldValues];
		}

		foreach ($fieldValues as $value)
		{
			if (is_array($value))
			{
				throw new InvalidFilterException('Nested arrays are not allowed in user field filters');
			}
		}

		foreach ($fieldValues as $value)
		{
			if ($userField['USER_TYPE_ID'] === 'datetime')
			{
				$value = new DateTime($value);
			}

			if (is_null($value))
			{
				$conditions[] = new Condition($field, '=', 0);
				$conditions[] = new Condition($field, '=', null);
				break;
			}

			if (in_array($operation, [self::OPERATION_LESS,
				self::OPERATION_LESS_EQ,
				self::OPERATION_GREAT,
				self::OPERATION_GREAT_EQ], true))
			{
				$conditions[] = new Condition($field, $operation, $value);
				break;
			}

			if ($operation === self::OPERATION_LIKE)
			{
				if (
					$needEscape
					&& is_scalar($value)
				)
				{
					$value = $this->escapeStencilCharacters($value);
				}
				$conditions[] = new Condition($field, 'like', '%' . $value . '%');
				break;
			}

			if ($operation === self::OPERATION_NOT)
			{
				$conditions[] = new Condition($field, '!=', $value);
				break;
			}

			$conditions[] = new Condition($field, '=', $value);
		}

		return $conditions;
	}

	/**
	 * Builds a filter over the multiple userfield storage b_utm_tasks_task for the "CRM element" field.
	 *
	 * Values: concrete element `{ABBR}_{id}`, whole static type `ALL_{entityTypeId}`,
	 * all smart processes `ALL_T`, no binding `NONE`. Filtering runs on the VALUE slug column of
	 * b_utm_tasks_task; the FIELD_ID index narrows the scan (VALUE itself is not indexed).
	 *
	 * $exclude inverts the whole selection per De Morgan - NOT (A OR B) = NOT A AND NOT B - so a task
	 * survives only when it matches none of the picked values, and "no binding" flips into "has any binding".
	 */
	private function buildCrmItemFilter($fieldValues, $helper, bool $exclude = false): ?ConditionTree
	{
		if (empty($fieldValues) || !Loader::includeModule('crm'))
		{
			return null;
		}

		if (!is_array($fieldValues))
		{
			$fieldValues = [$fieldValues];
		}

		$fieldId = $this->resolveCrmUfFieldId();
		if ($fieldId <= 0)
		{
			return null;
		}

		$slugs = [];
		$prefixes = [];
		$wantNone = false;

		foreach ($fieldValues as $value)
		{
			[$entityId, $token] = $this->parseCrmFilterValue((string)$value);

			if ($token === 'NONE')
			{
				$wantNone = true;
			}
			elseif ($token === 'ALL_T')
			{
				// Every smart-process slug starts with the dynamic-type prefix 'T'.
				$prefixes[] = 'T';
			}
			elseif (str_starts_with($token, 'ALL_'))
			{
				$prefix = $this->resolveCrmTypeAbbr((int)mb_substr($token, 4));
				if ($prefix !== '')
				{
					$prefixes[] = $prefix . '_';
				}
			}
			else
			{
				// The filter picker (ADD_ENTITY_ID_TO_RESULT) sends the selector entityId + bare id, so map it to
				// the stored slug; the cell click-filter already passes the slug and leaves entityId null.
				$slug = $entityId === null ? $token : $this->mapCrmSelectorValueToSlug($entityId, $token);
				if ($slug !== null && $slug !== '')
				{
					$slugs[] = $slug;
				}
			}
		}

		if (empty($slugs) && empty($prefixes) && !$wantNone)
		{
			return null;
		}

		return $exclude
			? $this->buildCrmItemExcludeFilter($slugs, $prefixes, $wantNone, $fieldId, $helper)
			: $this->buildCrmItemEqualFilter($slugs, $prefixes, $wantNone, $fieldId, $helper)
		;
	}

	/**
	 * Positive match: the task carries at least one of the picked bindings - or, for the synthetic
	 * "no binding" value, carries none at all.
	 *
	 * The value set is resolved uncorrelated through (FIELD_ID, VALUE), which ix_utm_tasks_task_field_value
	 * serves directly; only the "no binding" branch has to be evaluated per task.
	 */
	private function buildCrmItemEqualFilter(
		array $slugs,
		array $prefixes,
		bool $wantNone,
		int $fieldId,
		$helper,
	): ConditionTree
	{
		$tree = Query::filter();
		$tree->logic('or');

		$conditions = $this->buildCrmValueConditions($slugs, $prefixes, 'VALUE', $helper);
		if (!empty($conditions))
		{
			$tree->whereExpr(
				'%1$s IN (SELECT VALUE_ID FROM ' . CrmItemIndex::TABLE
					. " WHERE FIELD_ID = {$fieldId} AND (" . implode(' OR ', $conditions) . '))',
				['ID'],
			);
		}

		if ($wantNone)
		{
			$tree->whereExpr($this->buildCrmBindingExpression($fieldId, negated: true), ['ID']);
		}

		return $tree;
	}

	/**
	 * Exclusion. Every branch of the positive selection is negated and the tree switches to AND, so a task
	 * bound to several CRM elements drops out as soon as one of those bindings is excluded. Correlated
	 * NOT EXISTS rather than "ID NOT IN (...)" for the reason spelled out in buildTagAbsenceSubfilter().
	 */
	private function buildCrmItemExcludeFilter(
		array $slugs,
		array $prefixes,
		bool $wantNone,
		int $fieldId,
		$helper,
	): ConditionTree
	{
		$tree = Query::filter();
		$tree->logic('and');

		$conditions = $this->buildCrmValueConditions(
			$slugs,
			$prefixes,
			self::CRM_ITEM_ALIAS . '.VALUE',
			$helper,
		);
		if (!empty($conditions))
		{
			$tree->whereExpr(
				$this->buildCrmBindingExpression(
					$fieldId,
					negated: true,
					valueFilter: '(' . implode(' OR ', $conditions) . ')',
				),
				['ID'],
			);
		}

		// Excluding "no binding" is the same as requiring one.
		if ($wantNone)
		{
			$tree->whereExpr($this->buildCrmBindingExpression($fieldId), ['ID']);
		}

		return $tree;
	}

	/**
	 * VALUE predicates of the picked bindings, built against $column so one set serves both the
	 * uncorrelated positive subquery (bare VALUE) and the correlated one (alias-qualified).
	 *
	 * @return string[]
	 */
	private function buildCrmValueConditions(array $slugs, array $prefixes, string $column, $helper): array
	{
		$conditions = [];

		foreach ($slugs as $slug)
		{
			$conditions[] = $column . " = '" . $this->prepareForSprintf($helper->forSql($slug)) . "'";
		}

		foreach ($prefixes as $prefix)
		{
			$conditions[] = $this->buildCrmPrefixCondition($prefix, $column);
		}

		return $conditions;
	}

	/**
	 * EXISTS / NOT EXISTS over the CRM bindings of a single task, correlated by VALUE_ID to the outer task
	 * id (%1$s). $valueFilter narrows the check to specific bindings; without it it asks for any binding.
	 *
	 * The ORM sprintf()s whereExpr() expressions, so every literal % inside $valueFilter is doubled (see
	 * buildCrmPrefixCondition and prepareForSprintf) to keep the only real placeholder the %1$s task id.
	 */
	private function buildCrmBindingExpression(
		int $fieldId,
		bool $negated = false,
		string $valueFilter = '',
	): string
	{
		$alias = self::CRM_ITEM_ALIAS;

		return ($negated ? 'NOT EXISTS' : 'EXISTS')
			. ' (SELECT 1 FROM ' . CrmItemIndex::TABLE . " {$alias}"
			. " WHERE {$alias}.VALUE_ID = %1\$s AND {$alias}.FIELD_ID = {$fieldId}"
			. ($valueFilter === '' ? '' : " AND {$valueFilter}")
			. ')'
		;
	}

	/**
	 * Per-task member absence: NOT EXISTS over b_tasks_member correlated by TASK_ID.
	 * $userIds set  -> exclusion ("no member of $memberType among these users");
	 * $userIds null -> emptiness ("no member of $memberType at all").
	 */
	private function buildMemberAbsenceSubfilter(string $memberType, ?array $userIds = null): ConditionTree
	{
		$subQuery = TaskQueryBuilder::createQuery(
			TaskQueryBuilder::ALIAS_TASK_MEMBER,
			MemberTable::getEntity()
		);
		$subQuery->setSelect([new ExpressionField('MEMBER_EXISTS', '1')]);
		$subQuery->where('TASK_ID', new SqlExpression('%s')); // correlated to the outer task ID
		$subQuery->where('TYPE', $memberType);
		if (!empty($userIds))
		{
			$subQuery->whereIn('USER_ID', array_map('intval', $userIds));
		}

		return Query::filter()->whereExpr("NOT EXISTS({$subQuery->getQuery()})", ['ID']);
	}

	/**
	 * Per-task member presence: EXISTS over b_tasks_member correlated by TASK_ID and narrowed to the named
	 * users. Mirror of buildMemberAbsenceSubfilter(), used inside the OR group of member fields: the row of
	 * a task is kept once no matter how many of the named users are members of it, so the selection needs
	 * neither the join nor the DISTINCT its fanout forces.
	 *
	 * @param array $userIds Non empty; an empty list is dropped by the caller before it gets here.
	 */
	private function buildMemberPresenceSubfilter(string $memberType, array $userIds): ConditionTree
	{
		$subQuery = TaskQueryBuilder::createQuery(
			TaskQueryBuilder::ALIAS_TASK_MEMBER,
			MemberTable::getEntity()
		);
		$subQuery->setSelect([new ExpressionField('MEMBER_EXISTS', '1')]);
		$subQuery->where('TASK_ID', new SqlExpression('%s')); // correlated to the outer task ID
		$subQuery->where('TYPE', $memberType);
		$subQuery->whereIn('USER_ID', array_map('intval', $userIds));

		return Query::filter()->whereExpr("EXISTS({$subQuery->getQuery()})", ['ID']);
	}

	/**
	 * Indexed id set of the page: the union of the branches of the OR group, handed to the outer query as a
	 * condition on ids. Which of the two forms it takes depends on the order the page is read in.
	 *
	 * Ordered by ID alone the union is bounded: every branch is intersected with the whole result filter and
	 * cut at offset + limit in the order of the page, so no branch is read deeper than the page reaches.
	 *
	 * Under any other deterministic order every branch repeats the complete result query, adds its role and
	 * keeps its first offset + limit rows. The union of those branch prefixes contains the prefix of their
	 * union, so the outer query can still apply the original order and page without reading every member id.
	 */
	public function buildMemberUnionPageFilter(Query $resultQuery): ?ConditionTree
	{
		$where = $this->query->getWhere();
		if (($where['::LOGIC'] ?? 'AND') !== 'AND')
		{
			return null;
		}

		$branches = $where['::SUBFILTER-MEMBER_UNION'] ?? [];
		if (($branches['::LOGIC'] ?? null) !== 'OR')
		{
			return null;
		}

		$order = $resultQuery->getOrder();
		if ($order === [])
		{
			return $this->buildMemberUnionIdsFilter($branches);
		}
		if (array_keys($order) !== ['ID'])
		{
			return $this->buildMemberUnionOrderedPageFilter($branches, $resultQuery);
		}

		unset($branches['::LOGIC']);
		$matchingIds = clone $resultQuery;
		$matchingIds->setSelect(['ID'])->setDistinct(false)->setOrder([])->setLimit(null)->setOffset(0);
		$union = null;
		foreach ($branches as $key => $branch)
		{
			if (!$this->isSubFilter($key) || !is_array($branch))
			{
				return null;
			}

			$query = $this->buildMemberUnionBranchQuery($branch);
			if ($query === null)
			{
				return null;
			}

			// Apply the complete result filter, including the original OR for parents, before limiting a branch.
			$idField = $query->getEntity()->getDataClass() === MemberTable::class ? 'TASK_ID' : 'ID';
			$query->whereIn($idField, $matchingIds)
				->setDistinct(true)
				->setOrder(['ID' => $resultQuery->getOrder()['ID']])
				->setLimit($this->query->getOffset() + $this->query->getLimit())
			;
			if ($union === null)
			{
				$union = $query;
			}
			else
			{
				$union->union($query);
			}
		}

		if ($union === null)
		{
			return null;
		}

		$ids = (new Query(Entity::getInstanceByQuery($union)))->setSelect(['ID']);

		return Query::filter()->whereIn('ID', $ids);
	}

	private function buildMemberUnionOrderedPageFilter(array $branches, Query $resultQuery): ?ConditionTree
	{
		$order = $resultQuery->getOrder();
		if (!array_key_exists('ID', $order))
		{
			return $this->buildMemberUnionIdsFilter($branches);
		}

		$select = $this->getMemberUnionOrderedPageSelect($resultQuery);
		if ($select === null)
		{
			return $this->buildMemberUnionIdsFilter($branches);
		}

		unset($branches['::LOGIC']);
		$limit = $this->query->getOffset() + $this->query->getLimit();
		$union = null;
		foreach ($branches as $key => $branch)
		{
			if (!$this->isSubFilter($key) || !is_array($branch))
			{
				return null;
			}

			$branchQuery = $this->buildMemberUnionBranchQuery($branch);
			if ($branchQuery === null)
			{
				return null;
			}

			$query = clone $resultQuery;
			$query
				->setSelect($select)
				->whereIn('ID', $branchQuery)
				->setDistinct(true)
				->setOffset(0)
				->setLimit($limit)
			;
			if ($union === null)
			{
				$union = $query;
			}
			else
			{
				$union->union($query);
			}
		}

		if ($union === null)
		{
			return null;
		}

		$ids = (new Query(Entity::getInstanceByQuery($union)))->setSelect(['ID']);

		return Query::filter()->whereIn('ID', $ids);
	}

	private function getMemberUnionOrderedPageSelect(Query $resultQuery): ?array
	{
		$resultSelect = $resultQuery->getSelect();
		$select = ['ID'];
		foreach (array_keys($resultQuery->getOrder()) as $field)
		{
			if ($field === 'ID')
			{
				continue;
			}

			if (array_key_exists($field, $resultSelect))
			{
				$select[$field] = $resultSelect[$field];

				continue;
			}

			$key = array_search($field, $resultSelect, true);
			if ($key === false)
			{
				return null;
			}

			if (is_string($key))
			{
				$select[$key] = $resultSelect[$key];
			}
			else
			{
				$select[] = $field;
			}
		}

		return $select;
	}

	private function getRequiredProjectIds(array $filter): array
	{
		if (($filter['::LOGIC'] ?? 'AND') !== 'AND')
		{
			return [];
		}

		foreach ($filter as $key => $value)
		{
			if (in_array($key, ['GROUP_ID', '=GROUP_ID'], true))
			{
				$ids = (array)$value;
				$invalidIds = array_filter(
					$ids,
					static fn($id): bool => !is_scalar($id) || preg_match('/^[0-9]+$/D', (string)$id) !== 1 || (int)$id <= 0,
				);
				if ($ids !== [] && $invalidIds === [])
				{
					return array_map('intval', $ids);
				}
			}
			elseif ($this->isSubFilter($key) && is_array($value))
			{
				$ids = $this->getRequiredProjectIds($value);
				if ($ids !== [])
				{
					return $ids;
				}
			}
		}

		return [];
	}

	/**
	 * Unbounded union of the branches of the OR group: every task of the group, as an indexed id set and
	 * with no dependency on the order or on the page. Read by the counter, and by the page whenever the
	 * bounded form of buildMemberUnionPageFilter() does not apply.
	 */
	private function buildMemberUnionIdsFilter(array $filter): ?ConditionTree
	{
		if (($filter['::LOGIC'] ?? null) !== 'OR')
		{
			return null;
		}

		unset($filter['::LOGIC']);
		$union = null;
		$projectIds = $this->getRequiredProjectIds($this->query->getWhere());
		foreach ($filter as $key => $branch)
		{
			if (!$this->isSubFilter($key) || !is_array($branch))
			{
				return null;
			}

			$query = $this->buildMemberUnionBranchQuery($branch, $projectIds);
			if ($query === null)
			{
				return null;
			}

			if ($union === null)
			{
				$union = $query;
			}
			else
			{
				$union->union($query);
			}
		}

		if ($union === null)
		{
			return null;
		}

		// Materialize only participant IDs; the outer query retains access, hierarchy and other filters.
		$ids = (new Query(Entity::getInstanceByQuery($union)))->setSelect(['ID']);

		return Query::filter()->whereIn('ID', $ids);
	}

	private function buildMemberUnionBranchQuery(array $branch, array $projectIds = []): ?Query
	{
		$memberUnion = mb_strtolower((string)($branch['META:MEMBER_UNION'] ?? ''));
		unset($branch['META:MEMBER_UNION']);
		$key = array_key_first($branch);
		$memberTypes = [
			'ACCOMPLICE' => MemberTable::MEMBER_TYPE_ACCOMPLICE,
			'=ACCOMPLICE' => MemberTable::MEMBER_TYPE_ACCOMPLICE,
			'AUDITOR' => MemberTable::MEMBER_TYPE_AUDITOR,
			'=AUDITOR' => MemberTable::MEMBER_TYPE_AUDITOR,
		];
		if (count($branch) === 1 && isset($memberTypes[$key]) && $memberUnion === 'or')
		{
			$userIds = array_filter((array)$branch[$key]);
			if ($userIds === [])
			{
				return null;
			}

			$query = MemberTable::query()
				->setSelect(['ID' => 'TASK_ID'])
				->where('TYPE', $memberTypes[$key])
				->whereIn('USER_ID', array_map('intval', $userIds))
			;
			if ($projectIds !== [])
			{
				$query->whereIn('TASK.GROUP_ID', $projectIds);
			}

			return $query;
		}

		$columnKeys = ['RESPONSIBLE_ID', '=RESPONSIBLE_ID', 'CREATED_BY', '=CREATED_BY', '!REFERENCE:RESPONSIBLE_ID'];
		if (array_diff(array_keys($branch), $columnKeys) !== [])
		{
			return null;
		}

		$condition = $this->translateFilter($branch);
		if ($condition === null)
		{
			return null;
		}

		$query = TaskTable::query()->setSelect(['ID'])->where($condition);
		if ($projectIds !== [])
		{
			$query->whereIn('GROUP_ID', $projectIds);
		}

		return $query;
	}

	/**
	 * Per-task tag absence: NOT EXISTS over b_tasks_task_tag correlated by TASK_ID. The uncorrelated
	 * "ID NOT IN (SELECT TASK_ID ...)" form makes the database read the whole link table before the outer
	 * filter, access check and pagination narrow the candidate set.
	 */
	private function buildTagAbsenceSubfilter(): ConditionTree
	{
		$subQuery = TaskQueryBuilder::createQuery(
			TaskQueryBuilder::ALIAS_TASK_TAG,
			TaskTagTable::getEntity()
		);
		$subQuery->setSelect([new ExpressionField('TAG_EXISTS', '1')]);
		$subQuery->where('TASK_ID', new SqlExpression('%s')); // correlated to the outer task ID

		return Query::filter()->whereExpr("NOT EXISTS({$subQuery->getQuery()})", ['ID']);
	}

	/**
	 * Per-task tag exclusion: NOT EXISTS over the labels linked to the task, correlated by TASK_ID and narrowed
	 * to the named tags. Same reason as buildTagAbsenceSubfilter(): the uncorrelated "ID NOT IN (SELECT TASK_ID ...)"
	 * form makes the database read every task carrying a popular tag before the outer filter, access check and
	 * pagination narrow the candidate set.
	 *
	 * The names are embedded into the sub-SQL, and whereExpr() runs the whole expression through sprintf() once,
	 * so every % of a tag name is doubled: otherwise "100%" is read as a format specifier (ValueError) and
	 * "%1$s" would eat the correlation argument. The %s placeholder itself stays raw - it is the live argument.
	 *
	 * @param string[] $tags
	 */
	private function buildTagExclusionSubfilter(array $tags): ConditionTree
	{
		$subQuery = TaskQueryBuilder::createQuery(
			TaskQueryBuilder::ALIAS_TASK_TAG,
			LabelTable::getEntity()
		);
		$subQuery->setSelect([new ExpressionField('TAG_EXISTS', '1')]);

		$subQuery->registerRuntimeField(
			TaskQueryBuilder::ALIAS_TASK_TAG,
			(new ReferenceField(
				TaskQueryBuilder::ALIAS_TASK_TAG,
				TaskTagTable::getEntity(),
				Join::on('this.ID', 'ref.TAG_ID')
			))->configureJoinType('inner')
		);

		$subQuery->whereIn('NAME', array_map(fn (string $tag): string => $this->prepareForSprintf($tag), $tags));
		// correlated to the outer task ID
		$subQuery->where(TaskQueryBuilder::ALIAS_TASK_TAG . '.TASK_ID', new SqlExpression('%s'));

		return Query::filter()->whereExpr("NOT EXISTS({$subQuery->getQuery()})", ['ID']);
	}

	/**
	 * Builds the per-task subquery over labels linked to tasks, selecting TASK_ID for the tasks bound to every one
	 * of the named tags (AND union). The counting form is what the join path cannot express, so the "any of them"
	 * union goes through ALIAS_TASK_TAG_NAME instead of this subquery.
	 *
	 * @param string[] $tags
	 */
	private function buildAllTagsTaskIdSubQuery(array $tags, int $tagsCount): string
	{
		$subQuery = TaskQueryBuilder::createQuery(
			TaskQueryBuilder::ALIAS_TASK_TAG,
			LabelTable::getEntity()
		);

		$subQuery->setSelect([
			TaskQueryBuilder::ALIAS_TASK_TAG . '.TASK_ID',
		]);

		$subQuery->registerRuntimeField(
			TaskQueryBuilder::ALIAS_TASK_TAG,
			(new ReferenceField(
				TaskQueryBuilder::ALIAS_TASK_TAG,
				TaskTagTable::getEntity(),
				Join::on('this.ID', 'ref.TAG_ID')
			))->configureJoinType('inner')
		);

		$subQuery->whereIn('NAME', $tags);

		$subQuery->registerRuntimeField(
			'CNT',
			new ExpressionField(
				'CNT',
				'COUNT(%s)',
				TaskQueryBuilder::ALIAS_TASK_TAG . '.TASK_ID'
			)
		);
		$subQuery->addGroup(TaskQueryBuilder::ALIAS_TASK_TAG . '.TASK_ID');
		$subQuery->having('CNT', $tagsCount);

		return $subQuery->getQuery();
	}

	/**
	 * Tasks on the other end of a related task link, taken from both of its columns at once.
	 *
	 * @return list<int>
	 */
	private function resolveRelatedTaskIds(array $taskIds): array
	{
		$requested = array_fill_keys(array_map('intval', $taskIds), true);
		$requestedIds = array_keys($requested);

		$rows = RelatedTable::query()
			->setSelect(['TASK_ID', 'DEPENDS_ON_ID'])
			->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->whereIn('TASK_ID', $requestedIds)
					->whereIn('DEPENDS_ON_ID', $requestedIds)
			)
			->fetchAll()
		;

		$relatedTaskIds = [];
		foreach ($rows as $row)
		{
			$taskId = (int)$row['TASK_ID'];
			$dependsOnId = (int)$row['DEPENDS_ON_ID'];

			// A loop row would report the task as related to itself
			if ($taskId === $dependsOnId)
			{
				continue;
			}

			if (isset($requested[$taskId]))
			{
				$relatedTaskIds[$dependsOnId] = $dependsOnId;
			}

			if (isset($requested[$dependsOnId]))
			{
				$relatedTaskIds[$taskId] = $taskId;
			}
		}

		$relatedTaskIds = array_values($relatedTaskIds);
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);

		return $relatedTaskIds;
	}

	/**
	 * The "CRM element" filter value arrives in two shapes: the cell click-filter passes the stored slug
	 * directly (`D_15`, `ALL_2`, `NONE`), while the filter-field entity selector (ADD_ENTITY_ID_TO_RESULT)
	 * passes JSON `["{entityId}", "{id}"]`, where the concrete id is the bare CRM id and the type lives only
	 * in the selector entityId. Returns [entityId|null, token]; entityId is non-null only for the JSON form.
	 *
	 * @return array{0: ?string, 1: string}
	 */
	private function parseCrmFilterValue(string $value): array
	{
		try
		{
			$decoded = \Bitrix\Main\Web\Json::decode($value);
		}
		catch (\Bitrix\Main\ArgumentException)
		{
			return [null, $value];
		}

		if (is_array($decoded) && isset($decoded[0], $decoded[1]))
		{
			return [(string)$decoded[0], (string)$decoded[1]];
		}

		return [null, $value];
	}

	/**
	 * Maps an entity-selector concrete pick to the stored UF_CRM_TASK slug: static types resolve via
	 * CCrmOwnerType (token is the bare entity id), smart processes arrive as `{typeId}:{id}`. Mirrors the
	 * tasks.v2 CrmIdMapper / mappers.js contract.
	 */
	private function mapCrmSelectorValueToSlug(string $entityId, string $token): ?string
	{
		$mapper = new CrmIdMapper();

		$typeId = \CCrmOwnerType::ResolveID(mb_strtoupper($entityId));
		if ($typeId !== \CCrmOwnerType::Undefined)
		{
			return $mapper->mapToId($typeId, (int)$token);
		}

		if (str_contains($token, ':'))
		{
			[$dynamicTypeId, $itemId] = explode(':', $token, 2);

			return $mapper->mapToId((int)$dynamicTypeId, (int)$itemId);
		}

		return null;
	}

	private function resolveCrmUfFieldId(): int
	{
		static $fieldId = null;

		if ($fieldId === null)
		{
			$row = \Bitrix\Main\UserFieldTable::query()
				->setSelect(['ID'])
				->where('ENTITY_ID', 'TASKS_TASK')
				->where('FIELD_NAME', 'UF_CRM_TASK')
				->setLimit(1)
				->fetch()
			;
			$fieldId = (int)($row['ID'] ?? 0);
		}

		return $fieldId;
	}

	private function resolveCrmTypeAbbr(int $entityTypeId): string
	{
		if ($entityTypeId <= 0)
		{
			return '';
		}

		$abbr = \CCrmOwnerTypeAbbr::ResolveByTypeID($entityTypeId);

		return $abbr === \CCrmOwnerTypeAbbr::Undefined ? '' : $abbr;
	}

	/**
	 * Builds a sargable prefix condition on the VALUE slug column: VALUE LIKE 'prefix%' so the
	 * (FIELD_ID, VALUE(50)) index range-scans instead of scanning the whole field. The literal prefix
	 * (a CRM type abbreviation like D_, C_, T) has \ % _ ' escaped in one pass: the LIKE metacharacters
	 * are prefixed with a backslash so they match literally, the quote is escaped for the literal.
	 * This relies on LIKE's default escape character (backslash), which is identical on MySQL and
	 * PostgreSQL; no explicit ESCAPE clause is emitted on purpose, since ESCAPE '\\' breaks on
	 * PostgreSQL with standard_conforming_strings=on (the literal '\\' is two characters there, while
	 * ESCAPE requires exactly one). prepareForSprintf() then doubles every % because whereExpr() feeds
	 * the expression through sprintf() (the trailing wildcard % survives as %%).
	 */
	private function buildCrmPrefixCondition(string $prefix, string $column = 'VALUE'): string
	{
		$escaped = str_replace(['\\', '%', '_', "'"], ['\\\\', '\\%', '\\_', "\\'"], $prefix);
		$pattern = $escaped . '%';

		return $column . " LIKE '" . $this->prepareForSprintf($pattern) . "'";
	}

	/**
	 * @param string $value
	 * @return string
	 */
	private function prepareForSprintf(string $value): string
	{
		return str_replace('%', '%%', $value);
	}

	/**
	 * Escapes only literal % for a further sprintf() pass, leaving positional tokens (%1$s, %2$s, ...)
	 * intact. Used when already-built SQL is re-embedded into a whereExpr(): its literal % (LIKE wildcards)
	 * must be doubled, but any surviving positional placeholder is a live correlation the outer whereExpr
	 * still needs to fill.
	 */
	private function escapeSprintfLiteralPercent(string $value): string
	{
		return preg_replace('/%(?!\d+\$)/', '%%', $value);
	}

	/**
	 * Pre-escapes the values the root sub-select embeds into SQL of its own, so that they survive the sprintf()
	 * of the outer whereExpr() (see the ONLY_ROOT_TASKS case). Tag names are not listed here on purpose: the only
	 * tag condition that reaches sprintf() is the exclusion subfilter, which escapes them for its own pass, and
	 * escaping them twice would leave a doubled % in the pattern.
	 *
	 * @param array $filter
	 * @return array
	 */
	private function prepareForRootQuery(array $filter): array
	{
		foreach ($filter as $filterKey => $field)
		{
			$operation = $this->parseOperation($filterKey);
			if ($operation !== self::OPERATION_DEFAULT)
			{
				$filterKey = mb_substr($filterKey, mb_strlen($operation));
			}
			switch ($filterKey)
			{
				case 'META::ID_OR_NAME':
				case 'TITLE':
					$filter[$filterKey] = '%' . $this->prepareForSprintf((string)$field) . '%';
					break;

				case '::SUBFILTER-TITLE':
					foreach ($field as $fieldKey => $fieldValue)
					{
						$operation = $this->parseOperation($fieldKey);
						if ($operation === self::OPERATION_LIKE)
						{
							$filter[$filterKey][$fieldKey] = '%' . $this->prepareForSprintf((string)$fieldValue) . '%';
						}
						else
						{
							$filter[$filterKey][$fieldKey] = $this->prepareForSprintf((string)$fieldValue);
						}
					}
					break;

				default:
					if (strpos($filterKey, 'UF_') === 0)
					{
						$ufFieldValue = null;
						if (is_string($field))
						{
							$ufFieldValue = $field;
						}
						elseif (is_array($field))
						{
							$ufFieldValue = (string)$field['value'];
						}

						if (is_string($ufFieldValue))
						{
							if ($operation === self::OPERATION_LIKE)
							{
								$filter[$operation . $filterKey] =
									'%' . $this->prepareForSprintf($ufFieldValue) . '%';
							}
							else
							{
								$filter[$operation . $filterKey] = $this->prepareForSprintf($ufFieldValue);
							}
						}
					}
			}
		}

		return $filter;
	}

	private function isTitleMaskFilter(string $field, string $operation, mixed $value): bool
	{
		return $field === 'TITLE'
			&& $operation === self::OPERATION_DEFAULT
			&& is_string($value)
			&& strpbrk($value, '%_') !== false
			&& !str_contains($value, '\\%')
			&& !str_contains($value, '\\_')
		;
	}

	/**
	 * @param string $value
	 * @return string
	 */
	private function escapeStencilCharacters(string $value): string
	{
		return str_replace(['!', '_', '%'], ['\!', '\_', '\%'], $value);
	}

	private function wrapDateFilters(array $dateFilters): ConditionTree
	{
		$field = isset($dateFilters['CHANGED_DATE']) ? 'CHANGED_DATE' : 'ACTIVITY_DATE';
		$fieldDateFilters = $dateFilters[$field];
		$createdDateFilters = $dateFilters['CREATED_DATE'];

		$fieldDateFilter = Query::filter();
		foreach ($fieldDateFilters as $filter)
		{
			/** @var ConditionTree $filter */
			$fieldDateFilter->where($filter);
		}

		$createdDateFilter = Query::filter()->whereNull($field);
		foreach ($createdDateFilters as $filter)
		{
			/** @var ConditionTree $filter */
			$createdDateFilter->where($filter);
		}

		$subFilter = Query::filter();
		$subFilter
			->logic(ConditionTree::LOGIC_OR)
			->where($fieldDateFilter)
			->where($createdDateFilter);

		return $subFilter;
	}
}
