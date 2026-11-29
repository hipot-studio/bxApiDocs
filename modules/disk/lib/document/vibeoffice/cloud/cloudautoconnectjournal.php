<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class CloudAutoConnectJournal
{
	public const OPTION = 'disk_vibeoffice_cloud_autoconnect';
	public const STATES = ['idle', 'waiting', 'applying', 'registered', 'done', 'disabled'];
	private const DEFAULTS = [
		'state' => 'idle',
		'attempts' => 0,
		'reportAttempts' => 0,
		'lastCode' => '',
		'lastAt' => null,
		'nextAt' => null,
		'firstDelayAt' => null,
		'openRequestedAt' => null,
		'reportedAt' => null,
		'mismatchReportedAt' => null,
		'mismatchLoggedAt' => null,
		'clientId' => null,
		'proxyHost' => null,
		'domain' => null,
		'keyId' => null,
		'proxyCache' => null,
	];

	public static function read(bool $fresh = false): array
	{
		$raw = $fresh ? self::readFromDatabase() : Option::get('disk', self::OPTION, '', '');
		if ($raw === '')
		{
			return self::DEFAULTS;
		}

		try
		{
			$value = Json::decode($raw);
			if (!is_array($value))
			{
				return self::DEFAULTS;
			}

			return self::sanitize($value);
		}
		catch (\Throwable)
		{
			return self::DEFAULTS;
		}
	}

	public static function update(callable $change, ?ConnectionGuard $guard = null): Result
	{
		return ($guard ?? new ConnectionGuard())->withLock(static function () use ($change): Result {
			$fresh = self::read(true);
			$next = $change($fresh);
			if ($next === null || $next === $fresh)
			{
				return (new Result())->setData(['journal' => $fresh, 'changed' => false]);
			}
			$next = self::sanitize($next);
			Option::set('disk', self::OPTION, Json::encode($next), '');

			return (new Result())->setData(['journal' => $next, 'changed' => true]);
		});
	}

	public static function disable(?ConnectionGuard $guard = null): Result
	{
		return self::update(
			static fn(array $journal): ?array => $journal['state'] === 'disabled'
				? null
				: array_replace($journal, ['state' => 'disabled']),
			$guard,
		);
	}

	public static function requestImmediateAttempt(?int $now = null, ?ConnectionGuard $guard = null): bool
	{
		if (self::read()['openRequestedAt'] !== null)
		{
			return false;
		}

		$now ??= time();
		$guard ??= new ConnectionGuard();
		$result = $guard->withLock(static function () use ($now, $guard): Result {
			$result = self::update(static function (array $journal) use ($now): ?array {
				if (in_array($journal['state'], ['disabled', 'done'], true) || $journal['openRequestedAt'] !== null)
				{
					return null;
				}
				$journal['openRequestedAt'] = $now;
				if ($journal['attempts'] === 0)
				{
					$journal['nextAt'] = null;
				}

				return $journal;
			}, $guard);
			$data = $result->getData();
			if (
				$result->isSuccess()
				&& $data['changed']
				&& ($data['journal']['nextAt'] === null || $data['journal']['nextAt'] <= $now)
			)
			{
				AutoConnectSchedule::runSoon($now);
			}

			return $result;
		});

		return $result->isSuccess() && $result->getData()['changed'];
	}

	private static function readFromDatabase(): string
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$value = Application::getConnection()->queryScalar((new SqlExpression(
				'SELECT VALUE FROM b_option WHERE MODULE_ID = ?s AND NAME = ?s',
				'disk',
				self::OPTION,
			))->compile());

			return (string)$value;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function sanitize(array $value): array
	{
		$result = array_replace(self::DEFAULTS, array_intersect_key($value, self::DEFAULTS));
		if (
			!in_array($result['state'], self::STATES, true)
			|| !is_int($result['attempts']) || $result['attempts'] < 0
			|| !is_int($result['reportAttempts']) || $result['reportAttempts'] < 0
			|| !is_string($result['lastCode']) || !preg_match('/\A[a-z0-9_]{0,120}\z/D', $result['lastCode'])
		)
		{
			throw new \UnexpectedValueException('Invalid cloud autoconnect journal.');
		}
		foreach ([
			'lastAt', 'nextAt', 'firstDelayAt', 'openRequestedAt',
			'reportedAt', 'mismatchReportedAt', 'mismatchLoggedAt',
		] as $field)
		{
			if ($result[$field] !== null && (!is_int($result[$field]) || $result[$field] < 0))
			{
				throw new \UnexpectedValueException('Invalid cloud autoconnect time.');
			}
		}
		foreach (['clientId', 'proxyHost', 'domain', 'keyId'] as $field)
		{
			if ($result[$field] !== null && !is_string($result[$field]))
			{
				throw new \UnexpectedValueException('Invalid cloud autoconnect identifier.');
			}
		}
		if ($result['proxyCache'] !== null)
		{
			$cache = $result['proxyCache'];
			if (
				!is_array($cache)
				|| !array_key_exists('host', $cache)
				|| ($cache['host'] !== null && !is_string($cache['host']))
				|| !is_int($cache['at'] ?? null) || $cache['at'] < 0
			)
			{
				throw new \UnexpectedValueException('Invalid cloud autoconnect proxy cache.');
			}
			$result['proxyCache'] = ['host' => $cache['host'], 'at' => $cache['at']];
		}

		return $result;
	}
}
