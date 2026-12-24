<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

final class DataConnectionError
{
	public const ERROR_CONFLICT = 'data_connection_conflict';
	public const ERROR_BUSY = 'data_connection_busy';
	public const ERROR_UNAVAILABLE = 'data_connection_unavailable';
	public const ERROR_INVALID_ARGUMENT = 'data_connection_invalid_argument';
	public const ERROR_RATE_LIMIT = 'data_connection_rate_limit';
}
