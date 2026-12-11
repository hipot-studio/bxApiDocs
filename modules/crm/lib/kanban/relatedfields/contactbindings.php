<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

/**
 * Contact bindings of one deal of a kanban page, as {@see ContactBindingsLoader} read them.
 *
 * At most READ_LIMIT + 1 bindings are read: the last one only tells that the deal has more than READ_LIMIT.
 */
final class ContactBindings
{
	/**
	 * @param int $primaryContactId CONTACT_ID of the deal.
	 * @param int[] $otherContactIds Read contacts without the primary one, by SORT, then by contact ID.
	 * @param int $readCount Number of the read bindings, the primary one included.
	 */
	public function __construct(
		public readonly int $primaryContactId,
		public readonly array $otherContactIds,
		public readonly int $readCount,
	)
	{
	}

	public function isOverLimit(): bool
	{
		return $this->readCount > ContactBindingsLoader::READ_LIMIT;
	}
}
