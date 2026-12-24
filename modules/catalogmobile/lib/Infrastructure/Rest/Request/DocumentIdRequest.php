<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * An operation over a document named by its id alone.
 *
 * There is no type of the document in the input: the address of the method has already chosen the branch,
 * and the id is read as the id of the entity that branch works on - a store document for one resource, a
 * shipment marked as a realization for the other.
 */
class DocumentIdRequest extends Request
{
	#[PositiveNumber]
	public int $id;
}
