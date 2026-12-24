<?php
namespace Bitrix\Timeman\Controller;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\Controller;

use Bitrix\Main\Engine\ActionFilter\Scope;
use Bitrix\Main\Engine\Response\DataType\Page;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecordCollection;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecordTable;
use Bitrix\Timeman\Util\Form\Filter\Validator\NumberValidator;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\ToolEnabledFilter;

class WorktimeRecord extends Controller
{
	protected function getDefaultPreFilters()
	{
		return [
			new ToolEnabledFilter(),
			...parent::getDefaultPreFilters(),
			new Scope(Scope::REST),
		];
	}

	public function getAction($id)
	{
		$readableUserIds = [];
		$checkAccess = false;
		if (!$this->hasCurrentUserAccess())
		{
			$checkAccess = true;
			$readableUserIds = $this->getUserIdsWhoseRecordCurrentUserHaveAccess();
		}

		$validator = (new NumberValidator())->configureIntegerOnly(true)->configureMin(1);
		if (!$validator->validate($id)->isSuccess())
		{
			throw new ArgumentException('id must be integer, greater than 0');
		}

		$filter = ['ID' => $id];
		if ($checkAccess)
		{
			$filter['USER_ID'] = $readableUserIds;
		}

		$record = WorktimeRecordTable::query()
			->addSelect('*')
			->setFilter($filter)
			->fetchObject();

		return $record ? $this->convertRecordFields($record) : [];
	}

	public function listAction(PageNavigation $pageNavigation, $select = [], $filter = [], $order = [])
	{
		$select = $select ?: [];
		$order = $order ?: ['ID' => 'DESC'];
		if (!is_array($select))
		{
			throw new ArgumentException('Select must be an array.', 'select');
		}
		if (!is_array($filter))
		{
			throw new ArgumentException('Filter must be an array.', 'filter');
		}
		if (!is_array($order) && !is_string($order))
		{
			throw new ArgumentException('Order must be an array or a field name.', 'order');
		}

		$selectAliases = [];
		foreach ($select as $alias => $fieldName)
		{
			$field = $this->getScalarListField($fieldName, 'select');
			if (is_numeric($alias))
			{
				continue;
			}

			if (Entity::getInstance(WorktimeRecordTable::class)->hasField($alias))
			{
				if ($alias !== $field->getName())
				{
					throw new ArgumentException('A select alias cannot match another WorktimeRecord field.', 'select');
				}

				continue;
			}

			$selectAliases[$alias] = true;
		}
		$hasFilterAliases = $this->validateListFilter($filter, $selectAliases);
		foreach ((array)$order as $key => $value)
		{
			$field = is_numeric($key) ? $value : $key;
			if (!is_string($field) || !isset($selectAliases[$field]))
			{
				$this->getScalarListField($field, 'order');
			}
		}

		$select = empty($select) ? ['*'] : $select;
		if (!in_array('ID', $select, true))
		{
			$select[] = 'ID';
		}

		$readableUserIds = [];
		$checkAccess = false;
		if (!$this->hasCurrentUserAccess())
		{
			$checkAccess = true;
			$readableUserIds = $this->getUserIdsWhoseRecordCurrentUserHaveAccess();
		}

		if ($checkAccess)
		{
			if (empty($readableUserIds))
			{
				return [];
			}

			// Nested as a whole, the requested filter cannot widen the restriction with its own LOGIC.
			$filter = [$filter];
		}

		$query = WorktimeRecordTable::query()
			->setSelect($select)
			->setFilter($filter)
			->setOffset($pageNavigation->getOffset())
			->setLimit($pageNavigation->getLimit())
			->setOrder($order)
		;
		if ($checkAccess)
		{
			// Not in the array filter: a requested condition on USER_ID would retype the restriction there.
			$query->whereIn('USER_ID', $readableUserIds);
		}

		/** @var WorktimeRecordCollection $records */
		$records = $query->exec()->fetchCollection();

		$result = [];
		foreach ($records->getAll() as $record)
		{
			$result[] = $this->convertRecordFields($record);
		}

		if ($hasFilterAliases)
		{
			// Reuse the compiled filter so aliases retain their own comparison operators.
			return new Page('WORKTIME_RECORDS', $result, static fn(): int => (int)$query->queryCountTotal());
		}

		return new Page('WORKTIME_RECORDS', $result, function () use ($filter, $checkAccess, $readableUserIds) {
			if ($checkAccess)
			{
				// As getCount() counts, plus the restriction that the array filter does not carry.
				$row = WorktimeRecordTable::query()
					->addSelect(new ExpressionField('CNT', 'COUNT(1)'))
					->setFilter($filter)
					->whereIn('USER_ID', $readableUserIds)
					->exec()
					->fetch()
				;

				return (int)$row['CNT'];
			}

			return WorktimeRecordTable::getCount($filter);
		});
	}

	private function validateListFilter(array $filter, array $selectAliases): bool
	{
		$sqlWhere = new \CSQLWhere();
		$hasFilterAliases = false;
		foreach ($filter as $key => $value)
		{
			if ($key === 'LOGIC')
			{
				continue;
			}

			if (is_numeric($key))
			{
				if (is_array($value) && $this->validateListFilter($value, $selectAliases))
				{
					$hasFilterAliases = true;
				}

				continue;
			}

			$field = $sqlWhere->makeOperation($key)['FIELD'];
			if (isset($selectAliases[$field]))
			{
				$hasFilterAliases = true;
				continue;
			}

			$this->getScalarListField($field, 'filter');
		}

		return $hasFilterAliases;
	}

	private function getScalarListField(mixed $fieldName, string $parameter): ScalarField
	{
		if (
			is_string($fieldName)
			&& strpbrk($fieldName, '.:') === false
			&& WorktimeRecordTable::getEntity()->hasField($fieldName)
		)
		{
			$field = Entity::getInstance(WorktimeRecordTable::class)->getField($fieldName);
			if ($field instanceof ScalarField)
			{
				return $field;
			}
		}

		throw new ArgumentException('WorktimeRecord requires a scalar field.', $parameter);
	}

	private function hasCurrentUserAccess(): bool
	{
		if ($this->getCurrentUser()->isAdmin())
		{
			return true;
		}

		$accessUsers = \CTimeMan::getAccess();
		if (count($accessUsers['READ']) <= 0)
		{
			return false;
		}

		$canEditAll = in_array('*', $accessUsers['WRITE']);
		$canReadAll = in_array('*', $accessUsers['READ']);

		if ($canEditAll || $canReadAll)
		{
			return true;
		}

		return false;
	}

	private function getUserIdsWhoseRecordCurrentUserHaveAccess(): array
	{
		$accessUsers = \CTimeMan::getAccess();

		$directUsers = \CTimeMan::getDirectAccess($this->getCurrentUser()->getId());
		if (empty($directUsers))
		{
			return $accessUsers['READ'];
		}

		return array_intersect($accessUsers['READ'], $directUsers);
	}

	private function convertRecordFields(\Bitrix\Timeman\Model\Worktime\Record\WorktimeRecord $record)
	{
		return $this->convertKeysToCamelCase($record->collectValues());
	}
}
