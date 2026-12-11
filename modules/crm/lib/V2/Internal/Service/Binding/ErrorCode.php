<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

final class ErrorCode
{
	public const PERMISSION_DENIED = 'PERMISSION_DENIED';
	public const FEATURE_DISABLED = 'FEATURE_DISABLED';
	public const NOT_FOUND = 'NOT_FOUND';
	public const INVALID_TITLE = 'INVALID_TITLE';
	public const INVALID_CODE = 'INVALID_CODE';
	public const DUPLICATE_TITLE = 'DUPLICATE_TITLE';
	public const DUPLICATE_CODE = 'DUPLICATE_CODE';
	public const INVALID_OBJECT_ID = 'INVALID_OBJECT_ID';
	public const UNSUPPORTED_TYPE = 'UNSUPPORTED_TYPE';
	public const TYPE_NOT_FOUND = 'TYPE_NOT_FOUND';
	public const DUPLICATE_SOURCE = 'DUPLICATE_SOURCE';
	public const INVALID_PARENT = 'INVALID_PARENT';
	public const CYCLE = 'CYCLE';
	public const DEPTH_EXCEEDED = 'DEPTH_EXCEEDED';
	public const RELATION_MISSING = 'RELATION_MISSING';
	public const CONNECTED = 'CONNECTED';
	public const OBJECT_HAS_VALUES = 'OBJECT_HAS_VALUES';
	public const SOURCE_HAS_VALUES = 'SOURCE_HAS_VALUES';
	public const MULTIPLE_VALUES = 'MULTIPLE_VALUES';
	public const HAS_VALUES = 'HAS_VALUES';
	public const VALUES_UNAVAILABLE = 'VALUES_UNAVAILABLE';
	public const LOCK_TIMEOUT = 'LOCK_TIMEOUT';
	public const STORAGE_FAILED = 'STORAGE_FAILED';
	public const RELATION_USED = 'RELATION_USED';
	public const INVALID_ID = 'INVALID_ID';
	public const TYPE_SOURCE_USED = 'TYPE_SOURCE_USED';
	public const TYPE_CONNECTION_USED = 'TYPE_CONNECTION_USED';
	public const TYPE_SOURCE_AND_CONNECTION_USED = 'TYPE_SOURCE_AND_CONNECTION_USED';

	public static function isKnown(string $code): bool
	{
		return match ($code)
		{
			self::PERMISSION_DENIED,
			self::FEATURE_DISABLED,
			self::NOT_FOUND,
			self::INVALID_TITLE,
			self::INVALID_CODE,
			self::DUPLICATE_TITLE,
			self::DUPLICATE_CODE,
			self::INVALID_OBJECT_ID,
			self::UNSUPPORTED_TYPE,
			self::TYPE_NOT_FOUND,
			self::DUPLICATE_SOURCE,
			self::INVALID_PARENT,
			self::CYCLE,
			self::DEPTH_EXCEEDED,
			self::RELATION_MISSING,
			self::CONNECTED,
			self::OBJECT_HAS_VALUES,
			self::SOURCE_HAS_VALUES,
			self::MULTIPLE_VALUES,
			self::HAS_VALUES,
			self::VALUES_UNAVAILABLE,
			self::LOCK_TIMEOUT,
			self::STORAGE_FAILED,
			self::RELATION_USED,
			self::INVALID_ID,
			self::TYPE_SOURCE_USED,
			self::TYPE_CONNECTION_USED,
			self::TYPE_SOURCE_AND_CONNECTION_USED => true,
			default => false,
		};
	}
}
