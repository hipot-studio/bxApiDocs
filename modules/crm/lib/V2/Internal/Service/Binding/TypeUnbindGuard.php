<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\Conversion\Entity\EntityConversionMapTable;
use Bitrix\Crm\Relation\RelationType;
use Bitrix\Crm\V2\Internal\Repository\Binding\Repository;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;

final class TypeUnbindGuard
{
	public function __construct(private readonly Repository $repository = new Repository())
	{
	}

	public function check(int $parent, int $child): Result
	{
		$result = new Result();
		try
		{
			if ($parent === $child)
			{
				return $result;
			}

			$isParentRelation = $parent === OwnerType::COMPANY && $child === OwnerType::CONTACT;
			if (!$isParentRelation)
			{
				$isParentRelation = (bool)EntityConversionMapTable::query()
					->setSelect(['SRC_TYPE_ID'])
					->where('SRC_TYPE_ID', $parent)
					->where('DST_TYPE_ID', $child)
					->where('RELATION_TYPE', RelationType::BINDING)
					->setCacheTtl(0)
					->setLimit(1)
					->fetch()
				;
			}
			if (!$isParentRelation)
			{
				return $result;
			}

			$binding = $this->repository->findUsingEdge($parent, $child);
			if ($binding !== null)
			{
				$result->addError(FailureFactory::create(ErrorCode::RELATION_USED, ['TITLE' => $binding->title]));
			}
		}
		catch (SqlException|PersistenceException)
		{
			$result->addError(FailureFactory::create(ErrorCode::STORAGE_FAILED));
		}

		return $result;
	}
}
