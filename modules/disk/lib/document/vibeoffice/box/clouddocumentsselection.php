<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\BitrixHandler;
use Bitrix\Disk\Document\Vibeoffice\Feature;
use Bitrix\Disk\Document\OnlyOffice\OnlyOfficeHandler;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\SystemException;

/**
 * The administrator's current editor choice, read from the master database past the option cache of this process.
 * The editor selection is saved without the connection lock, so automatic activation must re-read it right before
 * switching the portal to the cloud editor.
 */
final class CloudDocumentsSelection
{
	private const SERVICE = 'default_viewer_service';
	private const ENABLED = 'documents_enabled';
	private const LOCK_NAME = 'disk_default_viewer_selection';
	private static int $depth = 0;

	/** @return array{service: string, custom: ?string, enabled: string} */
	public static function read(): array
	{
		$values = self::readOptions([self::SERVICE, Configuration::OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE, self::ENABLED]);
		$custom = $values[Configuration::OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE] ?? '';

		return [
			'service' => ($values[self::SERVICE] ?? '') !== '' ? $values[self::SERVICE] : BitrixHandler::getCode(),
			'custom' => $custom === '' ? null : $custom,
			'enabled' => $values[self::ENABLED] ?? '',
		];
	}

	/** The same choice from the option cache of this process: a cheap pre-check before a background attempt. */
	public static function readCached(): array
	{
		$value = static fn (string $name): string => (string)(Option::getRealValue('disk', $name, '') ?? '');
		$service = $value(self::SERVICE);
		$custom = $value(Configuration::OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE);

		return [
			'service' => $service !== '' ? $service : BitrixHandler::getCode(),
			'custom' => $custom === '' ? null : $custom,
			'enabled' => $value(self::ENABLED),
		];
	}

	public static function getLegacyVibeofficeSwitch(): ?bool
	{
		$value = self::readOptions([Feature::LEGACY_OPTION])[Feature::LEGACY_OPTION] ?? null;
		return $value === null ? null : $value === 'Y';
	}

	/** @param array{service: string, custom: ?string, enabled: string} $selection */
	public static function isCloudDocuments(array $selection): bool
	{
		return $selection['service'] === OnlyOfficeHandler::getCode() && $selection['custom'] === null
			&& $selection['enabled'] === 'Y';
	}

	/** An absent documents option can follow a reinstall. An explicit refusal always wins. */
	public static function allowsAutoConnect(array $selection): bool
	{
		return $selection['custom'] === null && in_array($selection['enabled'], ['Y', ''], true)
			&& in_array($selection['service'], [OnlyOfficeHandler::getCode(), BitrixHandler::getCode()], true);
	}

	/** @param array{service: string, custom: ?string, enabled: string} $selection */
	public static function isBuiltInWithDocuments(array $selection): bool
	{
		return $selection['service'] === BitrixHandler::getCode()
			&& ($selection['custom'] === null || $selection['custom'] === '')
			&& $selection['enabled'] === 'Y';
	}

	/**
	 * Serializes the administrator's editor choice with the automatic activation that reads it, so a choice saved
	 * between the check and the switch cannot be overridden. Re-entrant within one process: the activation itself
	 * saves the choice through the same command.
	 *
	 * @throws SystemException when another process holds the selection longer than $waitSeconds
	 */
	public static function withLock(callable $operation, int $waitSeconds): mixed
	{
		if (self::$depth > 0)
		{
			return $operation();
		}
		// On MySQL before 5.7.5 a second GET_LOCK in one session silently releases the first one, the connection lock
		// (ConnectionGuard) the caller may hold, so a dedicated MySQL session owns the selection lock. PostgreSQL
		// advisory locks of one session are independent, and pg_connect() would reuse the same handle anyway: there
		// the request connection owns the lock and is never closed here.
		$main = Application::getConnection();
		$dedicated = $main->getType() === 'mysql';
		$owner = $dedicated ? self::ownerConnection($main) : $main;
		try
		{
			if (!$owner->lock(self::LOCK_NAME, $waitSeconds))
			{
				throw new SystemException('The document editor selection is being changed. Try again.');
			}
			self::$depth++;
			try
			{
				return $operation();
			}
			finally
			{
				self::$depth--;
				$owner->unlock(self::LOCK_NAME);
			}
		}
		finally
		{
			if ($dedicated)
			{
				$owner->disconnect();
			}
		}
	}

	private static function ownerConnection(Connection $main): Connection
	{
		$configuration = $main->getConfiguration();
		unset($configuration['include_after_connected']);
		$owner = new ($main::class)($configuration);
		$owner->connect();

		return $owner;
	}

	/** @return array<string, string> */
	private static function readOptions(array $names): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			// Option::set() stores global disk options in b_option with lower-case names.
			$names = array_map('strtolower', $names);
			$rows = Application::getConnection()->query((new SqlExpression(
				'SELECT NAME, VALUE FROM b_option WHERE MODULE_ID = ?s AND NAME IN ('
					. implode(', ', array_fill(0, count($names), '?s')) . ')',
				'disk', ...$names,
			))->compile());
			$values = [];
			while ($row = $rows->fetch())
			{
				$values[strtolower((string)$row['NAME'])] = (string)$row['VALUE'];
			}

			return $values;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
