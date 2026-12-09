<?php

namespace Bitrix\Iblock\Infrastructure\Rest\Request\Element;

use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Interaction\Request\GetRequest as BaseGetRequest;

class GetRequest extends BaseGetRequest
{
	public ?int $iblockId = null;

	/**
	 * @deprecated Use iblockId. Kept for clients of the released method, hidden from the schema.
	 */
	#[Hidden]
	public ?int $iblock = null;
}
