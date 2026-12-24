<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field;

use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Type\DateTime;

/**
 * Field assembler for date fields
 */
class DateFieldAssembler extends FieldAssembler
{
	/**
	 * Prepare row with formatted dates
	 */
	protected function prepareRow(array $row): array
	{
		$row['data']['createdAt'] = (isset($row['data']['createdAt']))
			? DateTime::createFromTimestamp(strtotime($row['data']['createdAt']))?->format('d.m.Y')
			: ''
		;

		$row['data']['updatedAt'] = (isset($row['data']['updatedAt']))
			? DateTime::createFromTimestamp(strtotime($row['data']['updatedAt']))?->format('d.m.Y')
			: ''
		;

		return $row;
	}
}

