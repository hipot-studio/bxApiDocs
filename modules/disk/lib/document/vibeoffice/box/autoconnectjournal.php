<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Document\Vibeoffice\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Web\Json;

final class AutoConnectJournal
{
	public const OPTION = 'disk_vibeoffice_autoconnect';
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

	public static function disable(): void { self::save(array_replace(self::read(), ['state' => 'disabled'])); }

	/**
	 * Cloud documents are registered again: the administrator lifted the refusal that disabled the agent.
	 * Only a disabled journal starts over; any other state belongs to the agent and stays as it is.
	 * VibeOffice switched off on the portal ({@see Feature::isSwitchedOffOnPortal()}) is a refusal of its own:
	 * registering cloud documents does not lift it. The agent checks it again under the connection lock.
	 */
	public static function enable(): void
	{
		if (Feature::isSwitchedOffOnPortal()) { return; }
		if (self::read(true)['state'] === 'disabled') { self::save(self::DEFAULTS); }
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
		return $result;
	}
}
