<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Column;

use Bitrix\Main\Grid\Column\DataProvider;
use Bitrix\Main\Grid\Column\Type;

final class Provider extends DataProvider
{
	public function __construct(private readonly array $names)
	{
		parent::__construct();
	}

	public function prepareColumns(): array
	{
		$columns = [];
		foreach ([
			'ID', 'NAME', 'PROPERTY_TYPE', 'SORT', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'XML_ID',
		] as $id)
		{
			$type = Type::TEXT;
			if (in_array($id, ['ID', 'SORT'], true))
			{
				$type = Type::INT;
			}
			elseif (in_array($id, ['ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE'], true))
			{
				$type = Type::CHECKBOX;
			}
			$column = $this->createColumn($id)
				->setType($type)
				->setName($this->names[$id] ?? $id)
				->setTitle($this->names[$id] ?? $id)
				->setDefault(!in_array($id, ['FILTRABLE', 'XML_ID'], true))
			;
			if (in_array($id, ['ID', 'NAME', 'SORT', 'ACTIVE', 'FILTRABLE'], true))
			{
				$column->setSort($id);
			}
			if (!in_array($id, ['ID', 'PROPERTY_TYPE'], true))
			{
				$column->setEditable(true);
			}
			$columns[] = $column;
		}

		return $columns;
	}
}
