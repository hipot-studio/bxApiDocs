<?php

namespace Bitrix\Sign\Type\Access;

/**
 * Tells the access filter how a request key identifies the access item. Without it the filter
 * would have to guess by the value format, and a uid made of digits only could be read as a
 * primary key.
 */
final class ItemIdentifierType
{
	public const DOCUMENT_UID = 'documentUid';
	public const DOCUMENT_ID = 'documentId';
	public const MEMBER_UID = 'memberUid';

	/**
	 * @return array<self::*>
	 */
	public static function getAll(): array
	{
		return [
			self::DOCUMENT_UID,
			self::DOCUMENT_ID,
			self::MEMBER_UID,
		];
	}
}
