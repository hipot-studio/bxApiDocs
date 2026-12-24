<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Building a document product row out of the fields of the product wizard.
 *
 * The wizard calls the method on every one of its steps, long before the document itself is saved,
 * so the document is optional here even more often than in the other way of building a row.
 *
 * @see \Bitrix\CatalogMobile\Infrastructure\Rest\Dto\ProductFromWizardDto for the fields accepted
 */
class BuildProductModelFromWizardRequest extends Request
{
	/** Fields as the wizard names them: upper case with underscores. */
	public array $fields;

	public ?int $documentId = null;

	public ?string $documentType = null;

	public ?SelectStructure $select = null;
}
