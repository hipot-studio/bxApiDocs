<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Store;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\StoreDocumentDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\DeleteDocumentRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\DocumentIdRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\ListStoreDocumentRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\StoreDocumentActionService;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\StoreDocumentListService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * The store document is the entity of this resource; a realization is the entity of another one, and the
 * type of the document is therefore never a parameter here.
 *
 * Conducting, cancelling and deleting are operations of the life cycle rather than changes of a field, so
 * each of them has an address of its own instead of hiding inside a change of the document.
 *
 * The operations of the life cycle answer with a plain confirmation: neither the reloaded document nor a
 * patch for the row of a list. The old layer answered them in two shapes chosen by the place of the call,
 * and a public interface needs one answer that every caller can read the same way.
 */
#[DtoType(StoreDocumentDto::class)]
class Document extends AbstractController
{
	/**
	 * Lists the store documents of the requested types, the ones changed last coming first.
	 *
	 * A caller holding the right to one of the requested types is let in and answered without the
	 * documents of the types it may not read; a caller holding none of them is refused outright,
	 * rather than answered with an empty list.
	 *
	 * @restMethod catalogmobile.store.document.list
	 */
	public function listAction(
		ListStoreDocumentRequest $request,
		StoreDocumentListService $documentListService,
	): ListResponse
	{
		$fields = $request->select?->getStructuredList() ?? [];
		$pagination = $request->pagination ?? PaginationStructure::create([]);

		$rows = $documentListService->list(
			documentTypes: $request->documentTypes,
			fields: $fields,
			search: $request->search,
			ids: $request->getRequestedIds(),
			limit: $pagination->getLimit(),
			offset: $pagination->getOffset(),
		);

		return new ListResponse($this->getDtoMapper()->mapCollection($rows, $fields));
	}

	/**
	 * Conducts the document.
	 *
	 * @restMethod catalogmobile.store.document.conduct
	 */
	public function conductAction(
		DocumentIdRequest $request,
		StoreDocumentActionService $documentActionService,
	): BooleanResponse
	{
		$documentActionService->conduct($request->id);

		return new BooleanResponse();
	}

	/**
	 * Cancels the document.
	 *
	 * @restMethod catalogmobile.store.document.cancel
	 */
	public function cancelAction(
		DocumentIdRequest $request,
		StoreDocumentActionService $documentActionService,
	): BooleanResponse
	{
		$documentActionService->cancel($request->id);

		return new BooleanResponse();
	}

	/**
	 * Deletes the document. Only a draft goes: a conducted document is turned down by the catalog.
	 *
	 * @restMethod catalogmobile.store.document.delete
	 */
	public function deleteAction(
		DeleteDocumentRequest $request,
		StoreDocumentActionService $documentActionService,
	): DeleteResponse
	{
		$request->assertNoFilter();

		$documentActionService->delete($request->id);

		return new DeleteResponse();
	}
}
