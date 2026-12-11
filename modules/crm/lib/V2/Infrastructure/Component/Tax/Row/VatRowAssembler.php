<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\Tax\Row;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Grid\Row\RowAssembler;

final class VatRowAssembler extends RowAssembler
{
	public function __construct(
		array $visibleColumnIds,
		string $listUrl,
		private readonly string $emptyRateLabel,
	)
	{
		parent::__construct($visibleColumnIds);
	}

	protected function prepareFieldAssemblers(): array
	{
		return [];
	}

	public function prepareRows(array $rowsList): array
	{
		$editPageUrl = Container::getInstance()->getRouter()->getTaxEditUrl();
		foreach ($rowsList as &$row)
		{
			$data = $row['data'];
			$id = (int)$data['ID'];
			$excludeVat = $data['EXCLUDE_VAT'] === 'Y';
			$editUrl = $id > 0 && $editPageUrl !== null
				? (clone $editPageUrl)->addParams(['vat_id' => $id])->getUri()
				: ''
			;

			$row['id'] = $id;
			$row['data'] = [
				'ID' => $id,
				'NAME' => (string)$data['NAME'],
				'RATE' => $excludeVat ? null : (float)$data['RATE'],
				'ACTIVE' => $data['ACTIVE'] === 'Y' ? 'Y' : 'N',
				'C_SORT' => (int)$data['SORT'],
				'EXCLUDE_VAT' => $data['EXCLUDE_VAT'],
				'PATH_TO_VAT_EDIT' => $editUrl,
			];
			$row['columns'] = [
				'NAME' => $editUrl !== ''
					? '<a href="' . htmlspecialcharsbx($editUrl) . '">'
						. htmlspecialcharsbx((string)$data['NAME']) . '</a>'
					: htmlspecialcharsbx((string)$data['NAME']),
			];
			if ($excludeVat)
			{
				$row['columns']['RATE'] = htmlspecialcharsbx($this->emptyRateLabel);
				$row['editable']['RATE'] = false;
			}
		}
		unset($row);

		return $rowsList;
	}
}
