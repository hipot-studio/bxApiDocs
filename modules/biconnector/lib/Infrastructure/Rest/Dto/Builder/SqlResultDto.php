<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Access\BuilderFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Result of a SQL query as ExecuteSqlOperation answers it: the columns, the rows, their number, the limit applied
 * and whether the limit cut the rows (null when SQL Lab does not tell).
 */
#[FieldAccess(BuilderFieldAccessProvider::class)]
final class SqlResultDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_SQL_RESULT_DTO_FIELD_COLUMNS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public array $columns;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_SQL_RESULT_DTO_FIELD_ROWS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public array $rows;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_SQL_RESULT_DTO_FIELD_ROW_COUNT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $rowCount;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_SQL_RESULT_DTO_FIELD_LIMIT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $limit;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_SQL_RESULT_DTO_FIELD_TRUNCATED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $truncated;
}
