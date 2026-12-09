<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Debugger;

use Bitrix\Bizproc\Internal\Model\Debugger\DebugSessionTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Fields\Field;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM\Query\Query;

final class ClosedDebugSessionQuery extends Query
{
	private const TIME_FIELDS = ['END_TIME', 'START_TIME'];

	public function __construct()
	{
		parent::__construct(DebugSessionTable::getEntity());
	}

	public function addOrder($definition, $order = 'ASC')
	{
		parent::addOrder($definition, $order);

		if (
			strtoupper($order) === 'DESC'
			&& in_array($definition, self::TIME_FIELDS, true)
			&& $this->entity->getField($definition) instanceof ScalarField
		)
		{
			$this->order[$definition] = $this->getSortWithoutNulls(
				$this->order[$definition],
				$this->entity->getConnection()->getSqlHelper(),
			);
		}

		return $this;
	}

	public function registerRuntimeField($name, $fieldInfo = null)
	{
		$fieldName = $name instanceof Field ? $name->getName() : $name;
		if (
			in_array($fieldName, self::TIME_FIELDS, true)
			|| ($fieldInfo instanceof Field && in_array($fieldInfo->getName(), self::TIME_FIELDS, true))
		)
		{
			throw new ArgumentException('A closed session sort key must be a physical field.');
		}

		return parent::registerRuntimeField($name, $fieldInfo);
	}
}
