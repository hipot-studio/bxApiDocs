<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\Conversion\Entity\EntityConversionMapTable;
use Bitrix\Crm\Relation\RelationType;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Query\Query;

class ParentRelationPolicy
{
	public function __construct(private readonly SourceCatalog $catalog = new SourceCatalog())
	{
	}

	public function allows(int $parent, int $child): bool
	{
		if ($parent === $child)
		{
			return false;
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (!$this->catalog->contains($parent) || !$this->catalog->contains($child))
			{
				return false;
			}
			if ($parent === OwnerType::COMPANY && $child === OwnerType::CONTACT)
			{
				return true;
			}

			return (bool)EntityConversionMapTable::query()
				->setSelect(['SRC_TYPE_ID'])
				->where('SRC_TYPE_ID', $parent)
				->where('DST_TYPE_ID', $child)
				->where('RELATION_TYPE', RelationType::BINDING)
				->setLimit(1)
				->setCacheTtl(0)
				->fetch()
			;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Checks relation facts for source types already validated in the current snapshot.
	 *
	 * @param list<array{int, int}> $edges
	 */
	public function allowsAll(array $edges): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$required = [];
			foreach ($edges as [$parent, $child])
			{
				if ($parent === $child)
				{
					return false;
				}
				if ($parent !== OwnerType::COMPANY || $child !== OwnerType::CONTACT)
				{
					$required[$parent . ':' . $child] = [$parent, $child];
				}
			}
			foreach (array_chunk($required, 500, true) as $chunk)
			{
				$filter = Query::filter()->logic('or');
				foreach ($chunk as [$parent, $child])
				{
					$filter->where(
						Query::filter()
							->where('SRC_TYPE_ID', $parent)
							->where('DST_TYPE_ID', $child)
						,
					);
				}
				$rows = EntityConversionMapTable::query()
					->setSelect(['SRC_TYPE_ID', 'DST_TYPE_ID'])
					->where('RELATION_TYPE', RelationType::BINDING)
					->where($filter)
					->setCacheTtl(0)
					->exec()
				;
				while ($row = $rows->fetch())
				{
					unset($chunk[(int)$row['SRC_TYPE_ID'] . ':' . (int)$row['DST_TYPE_ID']]);
				}
				if ($chunk !== [])
				{
					return false;
				}
			}

			return true;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
