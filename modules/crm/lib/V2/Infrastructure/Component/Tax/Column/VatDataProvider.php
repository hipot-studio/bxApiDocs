<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\Tax\Column;

use Bitrix\Main\Grid\Column\DataProvider;
use Bitrix\Main\Grid\Column\Type;

final class VatDataProvider extends DataProvider
{
	public function __construct(private readonly array $names = [])
	{
		parent::__construct();
	}

	public function prepareColumns(): array
	{
		return [
			$this->createColumn('ID')
				->setType(Type::INT)
				->setName($this->name('ID'))
				->setSort('ID')
				->setDefault(false)
				->setNecessary(true)
			,
			$this->createColumn('NAME')
				->setType(Type::TEXT)
				->setName($this->name('NAME'))
				->setSort('NAME')
				->setDefault(true)
				->setEditable(true)
			,
			$this->createColumn('RATE')
				->setType(Type::FLOAT)
				->setName($this->name('RATE'))
				->setSort('RATE')
				->setDefault(true)
				->setEditable(true)
			,
			$this->createColumn('ACTIVE')
				->setType(Type::CHECKBOX)
				->setName($this->name('ACTIVE'))
				->setSort('ACTIVE')
				->setDefault(true)
				->setEditable(true)
			,
			$this->createColumn('C_SORT')
				->setType(Type::INT)
				->setName($this->name('C_SORT'))
				->setSort('SORT')
				->setSelect(['SORT'])
				->setDefault(true)
				->setEditable(true)
			,
		];
	}

	private function name(string $id): string
	{
		return $this->names[$id] ?? $id;
	}
}
