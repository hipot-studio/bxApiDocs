<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\RequisitePreset\Grid\Column;

use Bitrix\Crm\EntityPreset;
use Bitrix\Main\Grid\Column\DataProvider;
use Bitrix\Main\Grid\Column\Editable\ListConfig;
use Bitrix\Main\Grid\Column\Type;
use Bitrix\Main\Localization\Loc;

final class PresetDataProvider extends DataProvider
{
	public function prepareColumns(): array
	{
		$fields = ['ID', 'NAME', 'ACTIVE', 'SORT', 'COUNTRY_ID'];
		$columns = [];
		foreach ($fields as $id)
		{
			$name = (string)EntityPreset::getFieldCaption($id);
			$column = $this->createColumn($id)
				->setName($name)
				->setTitle($name)
				->setType(match ($id) {
					'ID', 'SORT' => Type::INT,
					'ACTIVE' => Type::DROPDOWN,
					default => Type::TEXT,
				})
				->setSort($id)
				->setDefault(!in_array($id, ['ID', 'COUNTRY_ID'], true))
			;
			if ($id === 'ACTIVE')
			{
				$column->setEditable(new ListConfig('ACTIVE', [
					'Y' => (string)Loc::getMessage('MAIN_YES'),
					'N' => (string)Loc::getMessage('MAIN_NO'),
				]));
			}
			elseif (in_array($id, ['NAME', 'SORT'], true))
			{
				$column->setEditable(true);
			}
			$columns[] = $column;
		}

		foreach (['COMPANY', 'CONTACT'] as $entity)
		{
			$id = 'REQUISITE_DEF_FOR_' . $entity;
			$name = (string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_DEFAULT_' . $entity);
			$columns[] = $this->createColumn($id)
				->setName($name)
				->setTitle($name)
				->setType(Type::CHECKBOX)
				->setDefault(true)
			;
		}

		return $columns;
	}
}
