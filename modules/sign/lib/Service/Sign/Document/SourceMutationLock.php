<?php

namespace Bitrix\Sign\Service\Sign\Document;

use Bitrix\Main;
use Bitrix\Sign\Service\Container;
use Psr\Log\LoggerInterface;

final class SourceMutationLock
{
	public const ERROR_SOURCE_BUSY = 'SIGN_DOCUMENT_SOURCE_BUSY';
	public const ERROR_SOURCE_RELEASE_FAILED = 'SIGN_DOCUMENT_SOURCE_RELEASE_FAILED';

	/** @var array<string, object> */
	private static array $reservations = [];
	/** @var array<int, true> */
	private static array $activeSlots = [];
	private readonly ?\Closure $connectionFactory;

	public function __construct(
		?callable $connectionFactory = null,
		private readonly ?LoggerInterface $logger = null,
	)
	{
		$this->connectionFactory = $connectionFactory === null ? null : \Closure::fromCallable($connectionFactory);
	}

	public function run(string $documentUid, callable $operation): Main\Result
	{
		if ($documentUid === '' || isset(self::$reservations[$documentUid]))
		{
			return $this->busyError();
		}

		$reservation = new \stdClass();
		self::$reservations[$documentUid] = $reservation;
		$connection = null;
		$slot = null;
		$acquired = false;
		$result = null;
		$name = 'sign:document-source:' . $documentUid;
		try
		{
			try
			{
				$connection = $this->connectionFactory !== null
					? ($this->connectionFactory)()
					: $this->createConnection($slot);
				if (
					!$connection instanceof Main\DB\MysqlCommonConnection
					&& !$connection instanceof Main\DB\PgsqlConnection
				)
				{
					$this->logFailure('unsupported driver');

					return $this->busyError();
				}
				if (!$connection->lock($name, 0))
				{
					return $this->busyError();
				}
				$acquired = true;
			}
			catch (\Throwable)
			{
				$this->logFailure('acquire');

				return $this->busyError();
			}

			$result = $operation();
			$result = $result instanceof Main\Result ? $result : new Main\Result();

			return $result;
		}
		finally
		{
			$releaseFailed = false;
			if ($acquired)
			{
				try
				{
					$releaseFailed = !$connection->unlock($name);
				}
				catch (\Throwable)
				{
					$releaseFailed = true;
				}
				if ($releaseFailed)
				{
					$this->logFailure('unlock');
				}
			}
			if ($connection instanceof Main\DB\MysqlCommonConnection)
			{
				try
				{
					$connection->disconnect();
				}
				catch (\Throwable)
				{
					$releaseFailed = true;
					$this->logFailure('disconnect');
				}
			}
			if ((self::$reservations[$documentUid] ?? null) === $reservation)
			{
				unset(self::$reservations[$documentUid]);
			}
			if ($slot !== null)
			{
				unset(self::$activeSlots[$slot]);
			}
			if ($releaseFailed && $result instanceof Main\Result)
			{
				$result->addError(new Main\Error('Document source lock release failed', self::ERROR_SOURCE_RELEASE_FAILED));
			}
		}
	}

	private function createConnection(?int &$slot): Main\DB\Connection
	{
		$pool = Main\Application::getInstance()->getConnectionPool();
		$default = $pool->getConnection();
		if (!$default instanceof Main\DB\MysqlCommonConnection)
		{
			return $default;
		}
		$slot = 0;
		while (isset(self::$activeSlots[$slot]))
		{
			$slot++;
		}
		self::$activeSlots[$slot] = true;
		$options = (int)($default->getConfiguration()['options'] ?? 0);

		return $pool->cloneConnection('default', 'sign_source_mutex_' . $slot, [
			'options' => $options & ~(Main\DB\Connection::PERSISTENT | Main\DB\Connection::DEFERRED),
			'include_after_connected' => '',
		]);
	}

	private function busyError(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error('Document source is busy', self::ERROR_SOURCE_BUSY));
	}

	private function logFailure(string $stage): void
	{
		try
		{
			($this->logger ?? Container::instance()->getLogger('Document'))->error(
				'Document source lock failed at {stage}',
				['stage' => $stage],
			);
		}
		catch (\Throwable)
		{
		}
	}
}
