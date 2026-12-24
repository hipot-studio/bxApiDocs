<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;

Loc::loadMessages(__FILE__);

/**
 * Deletion of a document.
 *
 * Not a {@see \Bitrix\Rest\V3\Interaction\Request\DeleteRequest}: there deletion goes either by an id or by
 * a filter, and here it goes by an id alone. The filter is still declared - a request carrying one is
 * turned down rather than served with the id it also carries, so that a caller expecting the whole
 * selection to go never gets a single document deleted instead.
 */
class DeleteDocumentRequest extends DocumentIdRequest
{
	/** Declared to be refused: see the description of the class. */
	public ?array $filter = null;

	/**
	 * @throws RequestValidationException
	 */
	public function assertNoFilter(): void
	{
		if ($this->filter === null)
		{
			return;
		}

		throw new RequestValidationException([
			new Error(
				(string)Loc::getMessage('CATALOGMOBILE_INFRASTRUCTURE_REST_REQUEST_DELETE_DOCUMENT_ERROR_FILTER_NOT_SUPPORTED'),
				'filter',
			),
		]);
	}
}
