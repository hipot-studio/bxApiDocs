<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\IBlock;

use Bitrix\Crm\V2\Internal\Service\ProductProperty\GridFilter;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;

final class ProductPropertyProvider
{
	private const PAGE_SIZE = 20;
	private const ROW_FIELDS = [
		'ID',
		'NAME',
		'PROPERTY_TYPE',
		'USER_TYPE',
		'SORT',
		'ACTIVE',
		'IS_REQUIRED',
		'MULTIPLE',
		'FILTRABLE',
		'XML_ID',
	];
	private const EXACT_FIELDS = [
		'ACTIVE',
		'FILTRABLE',
		'IS_REQUIRED',
		'MULTIPLE',
		'PROPERTY_TYPE',
		'USER_TYPE',
	];

	public function getPage(array $filter, array $order, int $page, int $iblockId): array
	{
		$query = $this->filteredQuery($filter, $iblockId)
			->setSelect(self::ROW_FIELDS)
			->setOrder((new GridFilter())->order($order))
			->setLimit(self::PAGE_SIZE)
			->setOffset((max(1, $page) - 1) * self::PAGE_SIZE)
		;

		$rows = [];
		$result = $query->exec();
		while ($row = $result->fetch())
		{
			$row['ID'] = (int)$row['ID'];
			$rows[] = $row;
		}

		return $rows;
	}

	public function getCount(array $filter, int $iblockId): int
	{
		return (int)$this->filteredQuery($filter, $iblockId)
			->setSelect(['ID'])
			->queryCountTotal()
		;
	}

	public function getMaxId(array $filter, int $iblockId): int
	{
		$row = $this->filteredQuery($filter, $iblockId)
			->setSelect(['ID'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		return (int)($row['ID'] ?? 0);
	}

	public function getNextIds(array $filter, int $iblockId, int $afterId, int $maxId): array
	{
		Loader::requireModule('iblock');
		if ($maxId <= 0)
		{
			return [];
		}

		$query = $this->filteredQuery($filter, $iblockId)
			->setSelect(['ID'])
			->where('ID', '>', max(0, $afterId))
			->where('ID', '<=', $maxId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::PAGE_SIZE)
		;

		$ids = [];
		$result = $query->exec();
		while ($row = $result->fetch())
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}

	private function filteredQuery(array $filter, int $iblockId): Query
	{
		Loader::requireModule('iblock');
		if ($iblockId <= 0)
		{
			throw new \InvalidArgumentException('Iblock ID must be positive');
		}

		$query = PropertyTable::query()->where('IBLOCK_ID', $iblockId);
		foreach (['NAME', 'XML_ID'] as $field)
		{
			if (isset($filter[$field]) && is_string($filter[$field]) && $filter[$field] !== '')
			{
				// Legacy NAME passes through ForSql and then ForSqlLike.
				$value = $filter[$field];
				if ($field === 'NAME' && str_contains($value, '\\'))
				{
					$escapedSlash = $query->getEntity()->getConnection()->getSqlHelper()->forSql('\\');
					$value = str_replace('\\', str_repeat('\\', 2 * substr_count($escapedSlash, '\\')), $value);
				}
				if ($field === 'NAME')
				{
					$value = '%' . $value . '%';
				}
				$pattern = new SqlExpression('?', $value);
				$pattern->setConnection($query->getEntity()->getConnection());
				// ExpressionField passes its template through sprintf before building SQL.
				$literal = str_replace('%', '%%', $pattern->compile());
				$query->whereExpr('%s LIKE ' . $literal, [$field]);
			}
		}

		foreach (self::EXACT_FIELDS as $field)
		{
			if (isset($filter[$field]) && is_string($filter[$field]) && $filter[$field] !== '')
			{
				$query->where($field, $filter[$field]);
			}
		}

		return $query;
	}
}
