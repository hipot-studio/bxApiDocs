<?php

namespace Bitrix\BIConnector\Access\Rls;

/**
 * The row access the BI Builder endpoint checked for this hit, handed on to the reading of the rows.
 *
 * Fail-closed for the reader: a gated hit without a record for the table it reads is a refusal; a hit that
 * is not gated has no viewer (the other entries of the data), and no condition applies to it.
 * Only the gate of the BI Builder endpoint, RlsAccessGate, writes here.
 */
final class RlsAccessContext
{
	private static bool $isGated = false;

	/** @var array<string, RlsAccess> By table code. */
	private static array $records = [];

	/**
	 * Marks the hit as one that came through the gate of the BI Builder endpoint.
	 */
	public static function markGated(): void
	{
		self::$isGated = true;
	}

	public static function isGated(): bool
	{
		return self::$isGated;
	}

	public static function set(string $tableCode, RlsAccess $access): void
	{
		self::$records[$tableCode] = $access;
	}

	public static function get(string $tableCode): ?RlsAccess
	{
		return self::$records[$tableCode] ?? null;
	}

	/**
	 * Drops the records and the mark both.
	 */
	public static function clear(): void
	{
		self::$isGated = false;
		self::$records = [];
	}
}
