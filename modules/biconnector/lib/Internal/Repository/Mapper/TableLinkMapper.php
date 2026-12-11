<?php

namespace Bitrix\BIConnector\Internal\Repository\Mapper;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Model\EO_TableLink;
use Bitrix\Main\Type\DateTime;

class TableLinkMapper
{
	/**
	 * @param array|EO_TableLink $row A fetched row with the column names as keys, or an ORM object.
	 */
	public function toEntity(array|EO_TableLink $row): TableLink
	{
		if ($row instanceof EO_TableLink)
		{
			$row = $row->collectValues();
		}

		$link = new TableLink(
			(string)($row['TABLE_CODE'] ?? ''),
			(string)($row['FIELD_CODE'] ?? ''),
			(string)($row['PARENT_TABLE_CODE'] ?? ''),
			(string)($row['PARENT_FIELD_CODE'] ?? ''),
			(int)($row['CREATED_BY_ID'] ?? 0),
			(int)($row['UPDATED_BY_ID'] ?? 0),
			($row['DATE_CREATE'] ?? null) instanceof DateTime ? $row['DATE_CREATE'] : null,
			($row['DATE_MODIFY'] ?? null) instanceof DateTime ? $row['DATE_MODIFY'] : null,
		);

		$id = (int)($row['ID'] ?? 0);
		$link->setId($id > 0 ? $id : null);

		return $link;
	}

	/**
	 * @return array The values of the columns for an add or an update, without the ID.
	 * An unset date is left out, so the default value of the model applies on add.
	 */
	public function toOrmFields(TableLink $link): array
	{
		$fields = [
			'TABLE_CODE' => $link->getTableCode(),
			'FIELD_CODE' => $link->getFieldCode(),
			'PARENT_TABLE_CODE' => $link->getParentTableCode(),
			'PARENT_FIELD_CODE' => $link->getParentFieldCode(),
			'CREATED_BY_ID' => $link->getCreatedById(),
			'UPDATED_BY_ID' => $link->getUpdatedById(),
		];
		if ($link->getDateCreate() !== null)
		{
			$fields['DATE_CREATE'] = $link->getDateCreate();
		}
		if ($link->getDateModify() !== null)
		{
			$fields['DATE_MODIFY'] = $link->getDateModify();
		}

		return $fields;
	}
}
