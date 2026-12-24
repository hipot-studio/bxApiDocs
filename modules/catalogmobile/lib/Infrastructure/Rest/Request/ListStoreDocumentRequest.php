<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Listing the store documents of the requested types.
 *
 * Not a {@see \Bitrix\Rest\V3\Interaction\Request\ListRequest}: the list has neither a free-form filter nor
 * a choice of ordering, and inheriting fields the layer would then ignore would promise more than it keeps.
 */
class ListStoreDocumentRequest extends Request
{
	use RequestedIds;

	/**
	 * Types of the documents to list. Required and not empty: a list of no types has nothing to answer
	 * with, and the right to read is held by type - naming none of them is an incomplete request rather
	 * than a request the caller has no right to.
	 *
	 * @var string[]
	 */
	#[NotEmpty]
	public array $documentTypes;

	/** Substring of the title. The title is the whole of the search: nothing else is looked through. */
	public ?string $search = null;

	public ?SelectStructure $select = null;

	public ?PaginationStructure $pagination = null;
}
