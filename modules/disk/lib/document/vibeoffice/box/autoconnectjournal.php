<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Document\Vibeoffice\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class AutoConnectJournal
{
	public const OPTION = 'disk_vibeoffice_autoconnect';
	public const DISABLED_BY_DOCS = 'docs';
	public const DISABLED_BY_VIBEOFFICE = 'vibeoffice';
	private const DEFAULTS = [
		'state' => 'idle', 'attempts' => 0, 'lastCode' => '', 'lastAt' => null,
		'nextAt' => null, 'reportedAt' => null, 'pendingSeenAt' => null,
	];

	public static function read(bool $fresh = false): array
	{
		$raw = $fresh ? self::readFromDatabase() : Option::get('disk', self::OPTION, '');
		if ($raw === '') { return self::DEFAULTS; }
		try
		{
			$value = Json::decode($raw);
			if (!is_array($value) || !in_array($value['state'] ?? null, ['idle', 'waiting', 'done', 'failed', 'disabled'], true)
				|| !is_int($value['attempts'] ?? null) || $value['attempts'] < 0 || $value['attempts'] > 24)
			{
				throw new \UnexpectedValueException('Invalid autoconnect journal.');
			}
			return self::sanitize($value);
		}
		catch (\Throwable)
		{
			return array_replace(self::DEFAULTS, ['state' => 'failed', 'lastCode' => 'vibeoffice_protocol_unsupported']);
		}
	}

	private static function readFromDatabase(): string
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			// save() writes the global option, not the site-specific b_option_site table.
			$row = Application::getConnection()->query((new SqlExpression(
				'SELECT VALUE FROM b_option WHERE MODULE_ID = ?s AND NAME = ?s',
				'disk', self::OPTION,
			))->compile())->fetch();
			return $row === false ? '' : (string)$row['VALUE'];
		}
		finally { $pool->useMasterOnly(false); }
	}

	public static function save(array $value): void
	{
		Option::set('disk', self::OPTION, Json::encode(self::sanitize($value)));
	}

	public static function reset(): void
	{
		// An administrator attempt must not add an option write when there is nothing to clear.
		if (self::read() !== self::DEFAULTS) { self::save(self::DEFAULTS); }
	}

	/**
	 * Docs unregistered by the administrator and VibeOffice switched off are separate refusals: switching VibeOffice
	 * back on lifts only its own, see {@see self::isDisabledByVibeofficeSwitch()}.
	 */
	public static function disable(string $by = self::DISABLED_BY_DOCS): void
	{
		$journal = self::read();
		// A Docs refusal stays when VibeOffice is switched off on top of it.
		$by = $journal['state'] === 'disabled' && self::disabledBy($journal) === self::DISABLED_BY_DOCS
			? self::DISABLED_BY_DOCS : $by;
		self::save(array_replace($journal, ['state' => 'disabled', 'disabledBy' => $by]));
	}

	public static function isDisabledByVibeofficeSwitch(): bool
	{
		$journal = self::read(fresh: true);

		return $journal['state'] === 'disabled' && self::disabledBy($journal) === self::DISABLED_BY_VIBEOFFICE;
	}

	private static function disabledBy(array $journal): string
	{
		if (isset($journal['disabledBy']))
		{
			return $journal['disabledBy'];
		}

		// Earlier versions kept no reason. Unregistering Docs removes the registration: a kept one means the switch.
		return (new \Bitrix\Disk\Document\OnlyOffice\Configuration())->getStoredCloudRegistrationData(true) !== null
			? self::DISABLED_BY_VIBEOFFICE : self::DISABLED_BY_DOCS;
	}

	public static function enable(): Result
	{
		return (new ConnectionGuard())->withLock(static function (): Result {
			$journal = self::read(fresh: true);
			if (Feature::isSwitchedOffOnPortal())
			{
				// Docs registered again lifts the Docs refusal; switching VibeOffice on lifts what is left.
				if ($journal['state'] === 'disabled' && ($journal['disabledBy'] ?? null) !== self::DISABLED_BY_VIBEOFFICE)
				{
					self::save(array_replace($journal, ['disabledBy' => self::DISABLED_BY_VIBEOFFICE]));
				}

				return (new Result())->setData(['wake' => false]);
			}

			if ($journal['state'] === 'done')
			{
				return (new Result())->setData(['wake' => false]);
			}
			if ($journal !== self::DEFAULTS)
			{
				self::save(self::DEFAULTS);
			}

			return (new Result())->setData(['wake' => true]);
		});
	}

	public static function requestAttempt(): bool
	{
		$result = (new ConnectionGuard())->withLock(static function (): Result {
			if (Feature::isSwitchedOffOnPortal())
			{
				return (new Result())->setData(['wake' => false]);
			}

			$journal = self::read(fresh: true);
			if (in_array($journal['state'], ['idle', 'waiting'], true))
			{
				if ($journal['nextAt'] !== null)
				{
					$journal['nextAt'] = null;
					self::save($journal);
				}

				return (new Result())->setData(['wake' => true]);
			}
			if ($journal['state'] === 'failed' && $journal['lastCode'] === 'vibeoffice_custom_server_selected')
			{
				self::save(self::DEFAULTS);

				return (new Result())->setData(['wake' => true]);
			}

			return (new Result())->setData(['wake' => false]);
		});

		return $result->getData()['wake'] ?? false;
	}

	private static function sanitize(array $value): array
	{
		$result = array_replace(self::DEFAULTS, array_intersect_key($value, self::DEFAULTS));
		if (!in_array($result['state'], ['idle', 'waiting', 'done', 'failed', 'disabled'], true)
			|| !is_int($result['attempts']) || $result['attempts'] < 0 || $result['attempts'] > 24
			|| !is_string($result['lastCode']) || !preg_match('/\A[a-z0-9_]{0,120}\z/D', $result['lastCode']))
		{
			throw new \UnexpectedValueException('Invalid autoconnect journal.');
		}
		foreach (['lastAt', 'nextAt', 'reportedAt', 'pendingSeenAt'] as $field)
		{
			if ($result[$field] !== null && (!is_int($result[$field]) || $result[$field] < 0))
			{
				throw new \UnexpectedValueException('Invalid autoconnect time.');
			}
		}
		if ($result['state'] === 'disabled'
			&& in_array($value['disabledBy'] ?? null, [self::DISABLED_BY_DOCS, self::DISABLED_BY_VIBEOFFICE], true))
		{
			$result['disabledBy'] = $value['disabledBy'];
		}
		if (isset($value['registrationDomain']) && is_string($value['registrationDomain']))
		{
			$result['registrationDomain'] = $value['registrationDomain'];
		}
		if (array_key_exists('recoveryRegistration', $value))
		{
			$identity = $value['recoveryRegistration'];
			if (!is_string($identity) || ($identity !== '' && !preg_match('/\A[a-f0-9]{64}\z/D', $identity)))
			{
				throw new \UnexpectedValueException('Invalid recovery registration.');
			}
			$result['recoveryRegistration'] = $identity;
		}
		if ($result['state'] === 'waiting' && ($value['previouslyConnected'] ?? null) === true)
		{
			$result['previouslyConnected'] = true;
		}
		if ($result['state'] === 'waiting' && is_int($value['proxyIndex'] ?? null) && $value['proxyIndex'] > 0
			&& $value['proxyIndex'] < PHP_INT_MAX)
		{
			$result['proxyIndex'] = $value['proxyIndex'];
		}
		if ($result['state'] === 'waiting' && ($value['docsRequested'] ?? false) === true)
		{
			$result['docsRequested'] = true;
		}
		$search = $value['docsSearch'] ?? null;
		if ($result['state'] === 'waiting' && is_array($search) && is_string($search['scope'] ?? null)
			&& preg_match('/\A[a-f0-9]{64}\z/D', $search['scope'])
			&& is_int($search['next'] ?? null) && $search['next'] >= 0
			&& is_int($search['misses'] ?? null) && $search['misses'] >= 0)
		{
			$result['docsSearch'] = ['scope' => $search['scope'], 'next' => $search['next'], 'misses' => $search['misses']];
		}
		if (($value['confirmPending'] ?? false) === true)
		{
			$result['confirmPending'] = true;
		}
		return $result;
	}
}
