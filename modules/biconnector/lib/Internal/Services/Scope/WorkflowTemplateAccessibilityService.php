<?php

namespace Bitrix\BIConnector\Internal\Services\Scope;

use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

class WorkflowTemplateAccessibilityService
{
	private const ID_FIELD = 'WORKFLOW_TEMPLATE_ID';
	private const NAME_FIELD = 'TEMPLATE.NAME';
	private const TEMPLATE_ID_FIELD = 'ID';
	private const TEMPLATE_NAME_FIELD = 'NAME';
	private const ID_ALIAS = 'TID';
	private const NAME_ALIAS = 'TNAME';
	private const UNNAMED_ALIAS = 'TUNNAMED';

	/**
	 * @param array<string, string> $orderBy ORM order by WORKFLOW_TEMPLATE_ID and/or TEMPLATE.NAME.
	 *
	 * @return array<array{id:int, name:string}>
	 *
	 * @throws ArgumentException
	 */
	public function findAccessibleForUser(
		int $userId,
		?string $search,
		int $limit,
		int $offset,
		array $orderBy = [self::NAME_FIELD => 'ASC'],
	): array
	{
		if ($userId <= 0 || !Loader::includeModule('bizproc'))
		{
			return [];
		}

		$this->assertOrderFields($orderBy);
		$order = $this->buildListOrder($orderBy);

		$query = $this->buildListBranch(
			$this->buildParticipantQuery($userId),
			self::ID_FIELD,
			self::NAME_FIELD,
			$search,
		)->setGroup([self::ID_FIELD, self::NAME_FIELD]);

		if ($this->isBizprocAdmin($userId))
		{
			$query->union($this->buildListBranch(
				$this->buildTemplatesWithProcessesQuery(),
				self::TEMPLATE_ID_FIELD,
				self::TEMPLATE_NAME_FIELD,
				$search,
			));
			$query->setUnionOrder($order);
			if ($limit > 0)
			{
				$query->setUnionLimit($limit)->setUnionOffset($offset);
			}
		}
		else
		{
			$query->setOrder($order);
			if ($limit > 0)
			{
				$query->setLimit($limit)->setOffset($offset);
			}
		}

		$result = [];
		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$result[] = [
				'id' => (int)$row['TID'],
				'name' => (string)$row['TNAME'],
			];
		}

		return $result;
	}

	public function isAccessibleForUser(int $userId, int $templateId): bool
	{
		if ($userId <= 0 || $templateId <= 0 || !Loader::includeModule('bizproc'))
		{
			return false;
		}

		if (
			$this->isBizprocAdmin($userId)
			&& $this->hasRow($this->buildTemplatesWithProcessesQuery(), self::TEMPLATE_ID_FIELD, $templateId)
		)
		{
			return true;
		}

		return $this->hasRow($this->buildParticipantQuery($userId), self::ID_FIELD, $templateId);
	}

	private function isBizprocAdmin(int $userId): bool
	{
		return (new \CBPWorkflowTemplateUser($userId))->isAdmin();
	}

	private function hasRow(Query $query, string $idField, int $templateId): bool
	{
		$row = $query
			->setSelect([$idField])
			->where($idField, $templateId)
			->setLimit(1)
			->exec()
			->fetch()
		;

		return $row !== false;
	}

	private function buildListBranch(Query $query, string $idField, string $nameField, ?string $search): Query
	{
		$query
			->registerRuntimeField(
				'',
				new ExpressionField(self::UNNAMED_ALIAS, 'CASE WHEN %s IS NULL THEN 1 ELSE 0 END', [$nameField])
			)
			->setSelect([
				self::ID_ALIAS => $idField,
				self::NAME_ALIAS => $nameField,
				self::UNNAMED_ALIAS,
			])
		;

		if ($search !== null && $search !== '')
		{
			$query->whereLike($nameField, '%' . $search . '%');
		}

		return $query;
	}

	/**
	 * @param array<string, string> $orderBy
	 *
	 * @return array<string, string>
	 */
	private function buildListOrder(array $orderBy): array
	{
		$order = [];
		foreach ($orderBy as $field => $direction)
		{
			if ($field === self::NAME_FIELD)
			{
				$order[self::UNNAMED_ALIAS] = 'ASC';
				$order[self::NAME_ALIAS] = $direction;
			}
			else
			{
				$order[self::ID_ALIAS] = $direction;
			}
		}
		$order[self::ID_ALIAS] ??= 'ASC';

		return $order;
	}

	private function buildTemplatesWithProcessesQuery(): Query
	{
		$query = WorkflowTemplateTable::query();
		$query->whereExists(
			WorkflowStateTable::query()
				->registerRuntimeField('', new ExpressionField('ONE', '1'))
				->setSelect(['ONE'])
				->where(self::ID_FIELD, new SqlExpression('?#.?#', $query->getInitAlias(), self::TEMPLATE_ID_FIELD))
		);

		return $query;
	}

	private function buildParticipantQuery(int $userId): Query
	{
		$subQuery = WorkflowUserTable::query()
			->addSelect('WORKFLOW_ID')
			->addFilter('=USER_ID', $userId)
		;

		$query = WorkflowStateTable::query();
		$query->registerRuntimeField(
			'',
			new Reference(
				'M',
				Entity::getInstanceByQuery($subQuery),
				Join::on('this.ID', 'ref.WORKFLOW_ID'),
				['join_type' => Join::TYPE_INNER]
			)
		);

		return $query;
	}

	/**
	 * @param array<string, string> $orderBy
	 *
	 * @throws ArgumentException
	 */
	private function assertOrderFields(array $orderBy): void
	{
		foreach (array_keys($orderBy) as $field)
		{
			if ($field !== self::ID_FIELD && $field !== self::NAME_FIELD)
			{
				throw new ArgumentException("Unsupported order field `{$field}`", 'orderBy');
			}
		}
	}
}
