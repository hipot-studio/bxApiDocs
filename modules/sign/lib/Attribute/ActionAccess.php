<?php

namespace Bitrix\Sign\Attribute;

use Attribute;

#[Attribute(flags: Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class ActionAccess
{
	public function __construct(
		public string $permission,
		/** @var null|\Bitrix\Sign\Type\Access\AccessibleItemType::* $itemType */
		public ?string $itemType = null,
		public ?string $itemIdOrUidRequestKey = null,
		/**
		 * How the request key identifies the access item, e.g. a document uid or a member uid
		 * for an action authorized by the permission on the member's document.
		 *
		 * @var null|\Bitrix\Sign\Type\Access\ItemIdentifierType::* $identifiedBy
		 */
		public ?string $identifiedBy = null,
	)
	{}
}
