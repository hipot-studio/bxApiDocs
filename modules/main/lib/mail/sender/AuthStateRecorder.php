<?php

declare(strict_types=1);

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Main\Mail\Smtp\AuthCheckResult;

class AuthStateRecorder
{
	public const BUDGET_OPTION = 'sender_smtp_auth_minute_budget';
	private const PORTAL_MINUTE_LIMIT = 10;
	private const PAIR_COOLDOWN_SECONDS = 3600;
	private const SMTP_TUPLE_FIELDS = ['server', 'port', 'protocol', 'login', 'password', 'isOauth', 'limit'];

	public function captureNativeSaveBaseline(int $senderId, ?string $generation): ?array
	{
		if ($senderId < 0 || ($senderId > 0 && !$this->validGeneration($generation)))
		{
			return null;
		}
		try
		{
			$connection = Application::getConnection();
			if (!$this->canOwnTransaction($connection))
			{
				return null;
			}
			if ($senderId === 0)
			{
				return ['senderId' => 0, 'generation' => null, 'order' => 0];
			}
			$row = $connection->query('SELECT OPTIONS FROM b_main_mail_sender WHERE ID = ' . $senderId)->fetch();
			$options = AuthStateProvider::decodeOptions($row['OPTIONS'] ?? null);
			if (!$this->matchesGeneration($options, $generation))
			{
				return null;
			}
			$state = $this->state($options);
			return [
				'senderId' => $senderId,
				'generation' => $generation,
				'order' => $this->order($state),
				'pending' => !empty($state['PENDING']),
			];
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public function recordNativeSave(
		int $senderId,
		string $generation,
		array $validatedSmtp,
		AuthCheckResult $outcome,
		?array $baseline = null
	): void
	{
		if (
			$outcome === AuthCheckResult::Unknown || $senderId <= 0 || !$this->validGeneration($generation)
			|| $baseline === null || !is_int($baseline['senderId'] ?? null)
			|| !is_int($baseline['order'] ?? null) || $baseline['order'] < 0
			|| ($baseline['senderId'] !== 0 && $baseline['senderId'] !== $senderId)
			|| ($baseline['senderId'] === 0 && (($baseline['generation'] ?? null) !== null || $baseline['order'] !== 0))
			|| ($baseline['senderId'] !== 0 && !is_string($baseline['generation'] ?? null))
			|| ($baseline['senderId'] !== 0 && $baseline['generation'] === $generation)
		)
		{
			return;
		}
		$this->mutate($senderId, function (array $options, Connection $connection) use (
			$senderId, $generation, $validatedSmtp, $outcome, $baseline
		): ?array {
			$state = $this->state($options);
			if (
				!$this->matchesGeneration($options, $generation)
				|| $this->currentSmtpTuple($senderId) !== $this->normalizeSmtpTuple($validatedSmtp)
				|| $this->order($state) > $baseline['order']
				|| (!empty($state['PENDING']) && ($state['RESERVED_GENERATION'] ?? $generation) === $generation)
				|| !$this->hasOrderCapacity($state)
			)
			{
				return null;
			}
			$order = $this->order($state) + 1;
			$state['RESERVED_GENERATION'] = $generation;
			$state['RESERVED_ORDER'] = $order;
			unset($state['RESERVED_AT']);
			$state['PENDING'] = false;
			$state = $this->applyOutcome(
				$state, $generation, $order, $outcome, $this->databaseEpoch($connection), 'settings_check',
			);
			$options['smtpAuthState'] = $state;
			return $options;
		});
	}

	public function reserve(int $senderId, string $generation): ?int
	{
		if ($senderId <= 0 || !$this->validGeneration($generation))
		{
			return null;
		}
		$order = null;
		$this->mutate($senderId, function (array $options, Connection $connection) use ($generation, &$order): ?array {
			if (!$this->matchesGeneration($options, $generation))
			{
				return null;
			}
			$state = $this->state($options);
			$now = $this->databaseEpoch($connection);
			if (
				!$this->hasOrderCapacity($state)
				|| (($state['RESERVED_GENERATION'] ?? null) === $generation
					&& (int)($state['RESERVED_AT'] ?? 0) > $now - self::PAIR_COOLDOWN_SECONDS)
			)
			{
				return null;
			}
			// Initialize the shared bucket only after the sender is locked and eligible.
			$connection->query("SELECT ID FROM b_module WHERE ID = 'main' FOR UPDATE")->fetch();
			$budget = $this->lockBudget($connection);
			$now = $this->databaseEpoch($connection);
			$bucket = intdiv($now, 60);
			$used = (int)($budget['bucket'] ?? -1) === $bucket ? (int)($budget['used'] ?? 0) : 0;
			if ($used >= self::PORTAL_MINUTE_LIMIT)
			{
				return null;
			}
			$this->writeBudget($connection, ['bucket' => $bucket, 'used' => $used + 1]);
			$order = $this->order($state) + 1;
			$state['RESERVED_GENERATION'] = $generation;
			$state['RESERVED_ORDER'] = $order;
			$state['RESERVED_AT'] = $now;
			$state['PENDING'] = true;
			$options['smtpAuthState'] = $state;
			return $options;
		}, true, $committed);

		return $committed ? $order : null;
	}

	public function record(int $senderId, string $generation, int $attemptOrder, AuthCheckResult $outcome): void
	{
		if ($senderId <= 0 || $attemptOrder <= 0 || !$this->validGeneration($generation))
		{
			return;
		}
		$this->mutate($senderId, function (array $options, Connection $connection) use (
			$generation, $attemptOrder, $outcome
		): ?array {
			$state = $this->state($options);
			if (
				!$this->matchesGeneration($options, $generation)
				|| ($state['RESERVED_GENERATION'] ?? null) !== $generation
				|| (int)($state['RESERVED_ORDER'] ?? 0) !== $attemptOrder
				|| empty($state['PENDING']) || (int)($state['APPLIED_ORDER'] ?? 0) >= $attemptOrder
			)
			{
				return null;
			}
			$state['PENDING'] = false;
			if ($outcome !== AuthCheckResult::Unknown)
			{
				$state = $this->applyOutcome(
					$state, $generation, $attemptOrder, $outcome, $this->databaseEpoch($connection), 'diagnostic',
				);
			}
			$options['smtpAuthState'] = $state;
			return $options;
		}, true);
	}

	private function mutate(
		int $senderId,
		callable $mutation,
		bool $diagnostic = false,
		?bool &$committed = null
	): void
	{
		$committed = false;
		$started = false;
		$previousLockTimeout = null;
		try
		{
			$connection = Application::getConnection();
			if (!$this->canOwnTransaction($connection))
			{
				return;
			}
			if ($diagnostic && $connection->getType() !== 'pgsql')
			{
				$previousLockTimeout = (int)$connection->queryScalar('SELECT @@SESSION.innodb_lock_wait_timeout');
				$connection->queryExecute('SET SESSION innodb_lock_wait_timeout = 1');
			}
			$connection->startTransaction();
			$started = true;
			if ($diagnostic && $connection->getType() === 'pgsql')
			{
				$connection->queryExecute("SET LOCAL lock_timeout = '1s'");
			}
			$row = $connection->query(
				'SELECT ID, EMAIL, PARENT_MODULE_ID, PARENT_ID, OPTIONS FROM b_main_mail_sender WHERE ID = '
				. $senderId . ' FOR UPDATE'
			)->fetch();
			if (!$row)
			{
				return;
			}
			$options = $mutation(AuthStateProvider::decodeOptions($row['OPTIONS']), $connection);
			if ($options === null)
			{
				return;
			}
			$raw = $connection->getSqlHelper()->forSql(serialize($options));
			$connection->queryExecute("UPDATE b_main_mail_sender SET OPTIONS = '{$raw}' WHERE ID = {$senderId}");
			$connection->commitTransaction();
			$started = false;
			$committed = true;
			\Bitrix\Main\Mail\Sender::clearSenderCache($senderId, $row['EMAIL']);
			\Bitrix\Main\Mail\Sender::clearIdentitySenderCache(
				$senderId, $row['PARENT_MODULE_ID'], isset($row['PARENT_ID']) ? (int)$row['PARENT_ID'] : null,
			);
		}
		catch (\Throwable)
		{
			// Diagnostics must not affect delivery or successful settings saves.
		}
		finally
		{
			if ($started)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Throwable)
				{
				}
			}
			if ($previousLockTimeout !== null)
			{
				try
				{
					$connection->queryExecute('SET SESSION innodb_lock_wait_timeout = ' . $previousLockTimeout);
				}
				catch (\Throwable)
				{
				}
			}
		}
	}

	private function lockBudget(Connection $connection): array
	{
		$helper = $connection->getSqlHelper();
		$table = $helper->quote('b_option');
		$value = $helper->quote('VALUE');
		$name = self::BUDGET_OPTION;
		$where = "MODULE_ID = 'main' AND NAME = '{$name}'";
		$row = $connection->query("SELECT {$value} FROM {$table} WHERE {$where} FOR UPDATE")->fetch();
		if (!$row)
		{
			$connection->queryExecute(
				"INSERT INTO {$table} (MODULE_ID, NAME, {$value}) VALUES ('main', '{$name}', '')"
			);
			return [];
		}
		return AuthStateProvider::decodeOptions($row['VALUE'] ?? null);
	}

	private function writeBudget(Connection $connection, array $budget): void
	{
		$helper = $connection->getSqlHelper();
		$table = $helper->quote('b_option');
		$value = $helper->quote('VALUE');
		$raw = $helper->forSql(serialize($budget));
		$name = self::BUDGET_OPTION;
		$connection->queryExecute(
			"UPDATE {$table} SET {$value} = '{$raw}' WHERE MODULE_ID = 'main' AND NAME = '{$name}'"
		);
	}

	private function state(array $options): array
	{
		$state = $options['smtpAuthState'] ?? [];
		if (!is_array($state))
		{
			return [];
		}
		$result = [];
		foreach (['RESULT_GENERATION', 'RESERVED_GENERATION'] as $key)
		{
			if (is_string($state[$key] ?? null) && $this->validGeneration($state[$key]))
			{
				$result[$key] = $state[$key];
			}
		}
		foreach (['APPLIED_ORDER', 'RESERVED_ORDER', 'RESERVED_AT'] as $key)
		{
			if (is_int($state[$key] ?? null) && $state[$key] >= 0)
			{
				$result[$key] = $state[$key];
			}
		}
		if (in_array($state['RESULT_KIND'] ?? null, ['success', 'failed'], true))
		{
			$result['RESULT_KIND'] = $state['RESULT_KIND'];
		}
		if (in_array($state['SOURCE'] ?? null, ['settings_check', 'diagnostic'], true))
		{
			$result['SOURCE'] = $state['SOURCE'];
		}
		if (is_string($state['CHECKED_AT'] ?? null) && strlen($state['CHECKED_AT']) === 19)
		{
			$result['CHECKED_AT'] = $state['CHECKED_AT'];
		}
		$result['PENDING'] = ($state['PENDING'] ?? false) === true;
		return $result;
	}

	private function applyOutcome(
		array $state,
		string $generation,
		int $order,
		AuthCheckResult $outcome,
		int $now,
		string $source
	): array
	{
		$state['RESULT_GENERATION'] = $generation;
		$state['RESULT_KIND'] = $outcome === AuthCheckResult::Success ? 'success' : 'failed';
		$state['SOURCE'] = $source;
		$state['CHECKED_AT'] = gmdate('Y-m-d H:i:s', $now);
		$state['APPLIED_ORDER'] = $order;
		return $state;
	}

	private function validGeneration(?string $generation): bool
	{
		return $generation !== null && preg_match('/^[a-f0-9]{32}$/D', $generation) === 1;
	}

	private function matchesGeneration(array $options, string $generation): bool
	{
		return is_array($options['smtp'] ?? null) && $options['smtp'] !== []
			&& ($options['smtpGeneration'] ?? AuthStateService::LEGACY_GENERATION) === $generation;
	}

	private function order(array $state): int
	{
		return max((int)($state['RESERVED_ORDER'] ?? 0), (int)($state['APPLIED_ORDER'] ?? 0));
	}

	private function hasOrderCapacity(array $state): bool
	{
		$order = $this->order($state);
		return $order >= 0 && $order < PHP_INT_MAX;
	}

	private function canOwnTransaction(Connection $connection): bool
	{
		return method_exists($connection, 'isTransactionActive') && !$connection->isTransactionActive();
	}

	private function databaseEpoch(Connection $connection): int
	{
		$sql = $connection->getType() === 'pgsql'
			? 'SELECT CAST(FLOOR(EXTRACT(EPOCH FROM statement_timestamp())) AS BIGINT)'
			: 'SELECT UNIX_TIMESTAMP()';
		return (int)$connection->queryScalar($sql);
	}

	private function currentSmtpTuple(int $senderId): array
	{
		$row = SenderTable::query()->setSelect(['OPTIONS'])->where('ID', $senderId)->setLimit(1)->fetch();
		return $this->normalizeSmtpTuple($row['OPTIONS']['smtp'] ?? []);
	}

	private function normalizeSmtpTuple(array $smtp): array
	{
		if (empty($smtp['protocol']))
		{
			$smtp['protocol'] = match ((int)($smtp['port'] ?? 0))
			{
				465 => 'smtps',
				587 => 'smtp',
				default => '',
			};
		}
		$tuple = [];
		foreach (self::SMTP_TUPLE_FIELDS as $field)
		{
			$tuple[$field] = match ($field)
			{
				'port', 'limit' => isset($smtp[$field]) ? (int)$smtp[$field] : null,
				'isOauth' => (bool)($smtp[$field] ?? false),
				default => (string)($smtp[$field] ?? ''),
			};
		}
		return $tuple;
	}
}
