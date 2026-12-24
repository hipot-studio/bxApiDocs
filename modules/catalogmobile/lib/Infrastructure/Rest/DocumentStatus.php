<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest;

/**
 * State codes of a document, shared by a store document and a realization alike.
 *
 * Each list names the state in its own words - a store document is conducted, a realization is shipped -
 * but the state itself is the same one, so the code stays common and the wording is left to the client.
 */
final class DocumentStatus
{
	public const CONDUCTED = 'Y';

	public const NOT_CONDUCTED = 'N';

	public const CANCELLED = 'C';
}
