<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Converting the prices of document product rows into another currency.
 *
 * The rows come from the caller rather than from the document, because the currency is changed in a
 * document that has not been saved yet just as often as in a saved one. Hence the optional document.
 */
class ConvertProductsCurrencyRequest extends Request
{
	/** Currency the prices are converted into. */
	public string $currencyId;

	/** Rows to convert, each one shaped as a document product row. Unknown keys of a row are dropped. */
	public array $items = [];

	public ?int $documentId = null;

	public ?string $documentType = null;

	public ?SelectStructure $select = null;
}
