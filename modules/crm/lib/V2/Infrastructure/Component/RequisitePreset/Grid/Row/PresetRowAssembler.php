<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\RequisitePreset\Grid\Row;

use Bitrix\Crm\EntityPreset;
use Bitrix\Main\Grid\Row\Assembler\Field\NumberFieldAssembler;
use Bitrix\Main\Grid\Row\Assembler\Field\StringFieldAssembler;
use Bitrix\Main\Grid\Row\RowAssembler;
use Bitrix\Main\Localization\Loc;

final class PresetRowAssembler extends RowAssembler
{
	protected function prepareFieldAssemblers(): array
	{
		return [
			new NumberFieldAssembler(false, ['ID', 'SORT']),
			new StringFieldAssembler(['NAME']),
		];
	}

	public function prepareRows(array $rowsList): array
	{
		$rowsList = parent::prepareRows($rowsList);
		$countries = EntityPreset::getCountryList();
		$visible = array_fill_keys($this->getVisibleColumnIds(), true);
		foreach ($rowsList as &$row)
		{
			$data = $row['data'];
			$row['editable'] = [
				'NAME' => (string)$data['NAME'],
				'ACTIVE' => (string)$data['ACTIVE'],
				'SORT' => (int)$data['SORT'],
			];
			$id = (int)$data['ID'];
			if (isset($visible['NAME']))
			{
				$name = htmlspecialcharsbx((string)$data['NAME']);
				$row['columns']['NAME'] = '<a href="#" data-testid="crm-config-preset-list-name-' . $id
					. '" onclick="BX.Crm.RequisitePresetList.get(\'CRM_REQUISITE_PRESET_LIST_V1\').edit('
					. $id . '); return false;">' . $name . '</a>';
			}
			if (isset($visible['ACTIVE']))
			{
				$row['columns']['ACTIVE'] = (string)Loc::getMessage($data['ACTIVE'] === 'Y' ? 'MAIN_YES' : 'MAIN_NO');
			}
			if (isset($visible['COUNTRY_ID']))
			{
				$countryId = (int)$data['COUNTRY_ID'];
				$row['columns']['COUNTRY_ID'] = htmlspecialcharsbx((string)($countries[$countryId] ?? $countryId));
			}
			foreach (['COMPANY', 'CONTACT'] as $entity)
			{
				$columnId = 'REQUISITE_DEF_FOR_' . $entity;
				if (isset($visible[$columnId]))
				{
				$row['columns'][$columnId] = (string)Loc::getMessage(
						$data[$columnId] === 'Y' ? 'MAIN_YES' : 'MAIN_NO'
					);
				}
			}
		}
		unset($row);

		return $rowsList;
	}
}
