<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\CatalogMobile\InventoryControl\Command\ConductDocumentCommand;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mobile\Helpers\ReadsApplicationErrors;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use CCatalogDocs;

Loc::loadMessages(__FILE__);

/**
 * Conducting, cancelling and deleting a store document.
 *
 * The type of the document is no longer a parameter: the address of the method has already chosen the
 * branch, and this service works on store documents alone. A realization arriving here by its id is a
 * document that is not in the store documents at all, so it is answered as missing rather than acted upon.
 *
 * Every side effect belongs to the catalog and stays there whole - the notifications of a changed and of
 * a deleted document included. Nothing of the kind is sent from this layer.
 */
final class StoreDocumentActionService
{
	use ReadsApplicationErrors;

	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * Conducts the document.
	 *
	 * The whole command of the module is run rather than the domain call inside it: conducting an arrival
	 * or a stock adjustment also carries the barcodes of the rows of the document over into the barcodes
	 * of the catalog, in the same transaction. A barcode already taken by another trade offer rolls the
	 * conducting back with it. Calling the catalog directly would quietly drop that half of the work.
	 *
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws \Bitrix\Rest\V3\Exception\EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function conduct(int $documentId): void
	{
		Loader::requireModule('catalog');

		$this->accessSupport->assertDocumentConductAccess($documentId);

		$result = (new ConductDocumentCommand($documentId, self::getCurrentUserId()))->execute();
		if (!$result->isSuccess())
		{
			throw self::refusal($result->getErrors());
		}
	}

	/**
	 * Cancels the document. The marks of a cancelled document are set by the catalog itself.
	 *
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws \Bitrix\Rest\V3\Exception\EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function cancel(int $documentId): void
	{
		Loader::requireModule('catalog');

		$this->accessSupport->assertDocumentCancelAccess($documentId);

		if (!CCatalogDocs::cancellationDocument($documentId, self::getCurrentUserId()))
		{
			throw $this->refusalByLastError('CATALOGMOBILE_INFRASTRUCTURE_REST_SERVICE_STORE_DOCUMENT_ACTION_ERROR_CANCEL_FAILED');
		}
	}

	/**
	 * Deletes the document.
	 *
	 * Only a draft goes: the catalog turns a conducted document down, and that rule is left where it is
	 * rather than repeated here - the reason it names reaches the caller as it was written.
	 *
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws \Bitrix\Rest\V3\Exception\EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function delete(int $documentId): void
	{
		Loader::requireModule('catalog');

		$this->accessSupport->assertDocumentDeleteAccess($documentId);

		if (!CCatalogDocs::delete($documentId))
		{
			throw $this->refusalByLastError('CATALOGMOBILE_INFRASTRUCTURE_REST_SERVICE_STORE_DOCUMENT_ACTION_ERROR_DELETE_FAILED');
		}
	}

	/**
	 * The domain operations of the catalog report a refusal by a false and leave the reason behind them,
	 * so an answer with no reason at all means the reason was lost, not that there was none.
	 */
	private function refusalByLastError(string $fallbackPhraseCode): RequestValidationException
	{
		$message = $this->getLastApplicationErrorText() ?: (string)Loc::getMessage($fallbackPhraseCode);

		return new RequestValidationException([new Error($message)]);
	}

	/**
	 * The single place where a refusal of the catalog becomes a refusal of this layer.
	 *
	 * The code of a catalog error names a reason - a conducted document, a row of a table - and never a
	 * field of the request, while the validation answer presents a code as a field. The text is therefore
	 * carried over and the code is left behind.
	 *
	 * @param Error[] $errors
	 */
	private static function refusal(array $errors): RequestValidationException
	{
		return new RequestValidationException(
			array_map(static fn(Error $error): Error => new Error($error->getMessage()), $errors),
		);
	}

	private static function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}
}
