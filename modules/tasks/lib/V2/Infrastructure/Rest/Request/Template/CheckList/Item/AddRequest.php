<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\Item;

/**
 * The identifier of the template stands next to the fields of the item on purpose: the domain checks that the
 * item belongs to the template by both identifiers, and v3 has no path of the method the owner could be read
 * from.
 */
class AddRequest extends \Bitrix\Rest\V3\Interaction\Request\AddRequest
{
	public int $templateId;
}
