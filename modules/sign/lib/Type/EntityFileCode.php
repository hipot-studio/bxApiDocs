<?php

namespace Bitrix\Sign\Type;

final class EntityFileCode
{
	public const SIGNED = 0;
	public const PRINT_VERSION = 1;

	/**
	 * Snapshot of a filled copy handed out to an employee. Never a signed document: it is written for a
	 * member of a hand-out document, who stays in `wait` and signs nothing.
	 */
	public const ISSUED = 2;

	/**
	 * @return list<self::*>
	 */
	public static function getAll(): array
	{
		return [
			self::SIGNED,
			self::PRINT_VERSION,
			self::ISSUED,
		];
	}
}
