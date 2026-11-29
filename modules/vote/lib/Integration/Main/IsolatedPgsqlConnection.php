<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Main;

use Bitrix\Main\DB\ConnectionException;
use Bitrix\Main\DB\PgsqlConnection;

/**
 * A PostgreSQL connection with a session of its own.
 *
 * pg_connect() returns the link it already has for an identical connection string, so a plain clone of the
 * default connection shares its session, and disconnecting the clone closes the connection of the hit.
 */
final class IsolatedPgsqlConnection extends PgsqlConnection
{
	protected function connectInternal()
	{
		if ($this->isConnected)
		{
			return;
		}

		$host = $this->host;
		$port = 0;
		if (($pos = strpos($host, ':')) !== false)
		{
			$port = (int)substr($host, $pos + 1);
			$host = substr($host, 0, $pos);
		}

		$connectionString = " host='" . addslashes($host) . "'";
		if ($port > 0)
		{
			$connectionString .= " port='" . addslashes((string)$port) . "'";
		}
		$connectionString .= " dbname='" . addslashes($this->database) . "'";
		$connectionString .= " user='" . addslashes($this->login) . "'";
		$connectionString .= " password='" . addslashes($this->password) . "'";
		if (isset($this->configuration['charset']))
		{
			$connectionString .= " options='--client_encoding=" . $this->configuration['charset'] . "'";
		}

		set_error_handler([$this, 'connectionErrorHandler']);
		try
		{
			$connection = @pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW);
		}
		finally
		{
			restore_error_handler();
		}

		if (!$connection)
		{
			throw new ConnectionException(
				'Pgsql connect error [' . $this->host . ']',
				error_get_last()['message'] ?? '',
			);
		}

		$this->resource = $connection;
		$this->isConnected = true;

		$this->configureErrorVerbosity();
		$this->afterConnected();
	}
}
