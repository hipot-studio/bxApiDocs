<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Sql;

use Bitrix\BIConnector\Internal\Operation\Builder\Sql\ExecuteSqlOperation;
use Bitrix\Main\Validation\Rule\Range;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Arguments of biconnector.builder.sql.execute, named as execute_sql names them.
 */
final class ExecuteSqlRequest extends Request
{
	/** A single read-only SELECT valid for the BI database; tables are referenced as "bitrix24"."TABLE_NAME". */
	public string $sql;

	/** Rows to return. */
	#[Range(1, ExecuteSqlOperation::MAX_LIMIT)]
	public int $limit = ExecuteSqlOperation::DEFAULT_LIMIT;
}
