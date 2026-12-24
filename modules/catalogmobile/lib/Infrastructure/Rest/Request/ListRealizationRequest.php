<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Listing the realizations.
 *
 * Not shared with the listing of store documents even though the two look alike: the search of this list
 * goes over the number of the shipment and the types decide admission alone, so a shared class would
 * document one list with the words of the other.
 */
class ListRealizationRequest extends Request
{
	use RequestedIds;

	/**
	 * Types of the documents to list. Required and not empty, and only admission depends on them: a
	 * realization is a shipment, so there is no type in the query to narrow the answer down by. Naming
	 * none of them is an incomplete request rather than a request the caller has no right to.
	 *
	 * @var string[]
	 */
	#[NotEmpty]
	public array $documentTypes;

	/** Substring of the number of the shipment. The number is the whole of the search: nothing else is looked through. */
	public ?string $search = null;

	public ?SelectStructure $select = null;

	public ?PaginationStructure $pagination = null;
}
