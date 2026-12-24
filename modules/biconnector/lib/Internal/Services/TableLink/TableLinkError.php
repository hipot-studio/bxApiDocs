<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;

/**
 * Stable codes of the errors of a link between tables. The message of an error is its code: the phrase is put
 * by TableLinkErrorPresenter. The refusal to delete a parent dataset is the exception: see TableLinkParentGuard.
 */
final class TableLinkError
{
	public const REQUIRED = 'TABLE_LINK_REQUIRED';
	public const TABLE_NOT_FOUND = 'TABLE_LINK_TABLE_NOT_FOUND';
	public const PARENT_NOT_FOUND = 'TABLE_LINK_PARENT_NOT_FOUND';
	public const SAME_TABLE = 'TABLE_LINK_SAME_TABLE';
	public const SOURCE_NOT_SUPPORTED = 'TABLE_LINK_SOURCE_NOT_SUPPORTED';
	public const FIELD_NOT_FOUND = 'TABLE_LINK_FIELD_NOT_FOUND';
	public const FIELD_NOT_SUPPORTED = 'TABLE_LINK_FIELD_NOT_SUPPORTED';
	public const ALREADY_EXISTS = 'TABLE_LINK_ALREADY_EXISTS';
	public const NOT_FOUND = 'TABLE_LINK_NOT_FOUND';
	public const TABLE_CODE_MISMATCH = 'TABLE_LINK_TABLE_CODE_MISMATCH';
	public const CYCLE = 'TABLE_LINK_CYCLE';
	public const TOO_DEEP = 'TABLE_LINK_TOO_DEEP';
	public const PARENT_HAS_CHILDREN = 'TABLE_LINK_PARENT_HAS_CHILDREN';
	public const PAYLOAD_INVALID = 'TABLE_LINK_PAYLOAD_INVALID';
	public const FEATURE_DISABLED = 'TABLE_LINK_FEATURE_DISABLED';
	public const ACCESS_DENIED = 'TABLE_LINK_ACCESS_DENIED';
	public const FIELD_TYPE = 'TABLE_LINK_FIELD_TYPE';
	public const TOO_MANY_TABLES = 'TABLE_LINK_TOO_MANY_TABLES';

	/**
	 * The reasons to skip a default link. They go to the log of the module and never to the user, so they are not
	 * codes of the contract.
	 */
	public const PRESET_NEIGHBOUR_LINK = 'TABLE_LINK_PRESET_NEIGHBOUR_LINK';
	public const PRESET_GROUPS_DIFFER = 'TABLE_LINK_PRESET_GROUPS_DIFFER';

	private const CODES = [
		self::REQUIRED,
		self::TABLE_NOT_FOUND,
		self::PARENT_NOT_FOUND,
		self::SAME_TABLE,
		self::SOURCE_NOT_SUPPORTED,
		self::FIELD_NOT_FOUND,
		self::FIELD_NOT_SUPPORTED,
		self::ALREADY_EXISTS,
		self::NOT_FOUND,
		self::TABLE_CODE_MISMATCH,
		self::CYCLE,
		self::TOO_DEEP,
		self::PARENT_HAS_CHILDREN,
		self::PAYLOAD_INVALID,
		self::FEATURE_DISABLED,
		self::ACCESS_DENIED,
		self::FIELD_TYPE,
		self::TOO_MANY_TABLES,
	];

	/**
	 * @return string[] Every code of the contract.
	 */
	public static function getCodes(): array
	{
		return self::CODES;
	}

	/**
	 * @param string $code One of the class constants.
	 * @param array $customData Passed to the caller as is; null when empty.
	 *
	 * @throws ArgumentException When the code is not one of the contract.
	 */
	public static function create(string $code, array $customData = []): Error
	{
		if (!in_array($code, self::CODES, true))
		{
			throw new ArgumentException("Unknown table link error code {$code}", 'code');
		}

		return new Error($code, $code, $customData === [] ? null : $customData);
	}
}
