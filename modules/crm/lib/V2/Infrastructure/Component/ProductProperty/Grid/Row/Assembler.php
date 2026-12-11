<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Row;

use Bitrix\Main\Grid\Row\RowAssembler;

final class Assembler extends RowAssembler
{
	public function __construct(
		array $visibleColumnIds,
		private readonly string $editUrlTemplate,
		private readonly array $typeNames,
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
		foreach ($rowsList as &$row)
		{
			$data = $row['data'];
			$id = (int)$data['ID'];
			$type = (string)$data['PROPERTY_TYPE'];
			if (!empty($data['USER_TYPE']))
			{
				$type .= ':' . $data['USER_TYPE'];
			}
			$isRequired = $data['IS_REQUIRED'] ?? 'N';
			$row['columns'] = [
				'NAME' => $this->nameCell($id, (string)$data['NAME']),
				'PROPERTY_TYPE' => htmlspecialcharsbx($this->typeNames[$type] ?? $type),
				'IS_REQUIRED' => $isRequired,
				'XML_ID' => htmlspecialcharsbx((string)($data['XML_ID'] ?? '')),
			];
			$row['data']['PROPERTY_TYPE'] = $this->typeNames[$type] ?? $type;
			$row['data']['IS_REQUIRED'] = $isRequired;
			foreach (['XML_ID', 'NAME'] as $field)
			{
				$row['data'][$field] = (string)($data[$field] ?? '');
			}
		}
		unset($row);

		return $rowsList;
	}

	private function nameCell(int $id, string $name): string
	{
		$url = str_replace('#prop_id#', (string)$id, $this->editUrlTemplate);
		$scheme = parse_url($url, PHP_URL_SCHEME);
		if ($scheme === false || ($scheme !== null && !in_array(strtolower($scheme), ['http', 'https'], true)))
		{
			return htmlspecialcharsbx($name);
		}

		return '<a data-role="crm-product-property-grid-edit" href="'
			. htmlspecialcharsbx($url)
			. '">' . htmlspecialcharsbx($name) . '</a>';
	}
}
