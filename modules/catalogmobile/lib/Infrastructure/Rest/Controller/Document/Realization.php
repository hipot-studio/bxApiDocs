<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Document;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\RealizationDocumentDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\DeleteDocumentRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\DocumentIdRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\ListRealizationRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\RealizationActionService;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\RealizationListService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * The realization is the entity of this resource; a store document is the entity of another one, and the
 * type of the document is therefore never a parameter here.
 *
 * Conducting, cancelling and deleting are operations of the life cycle rather than changes of a field, so
 * each of them has an address of its own instead of hiding inside a change of the realization.
 *
 * The operations of the life cycle answer with a plain confirmation: neither the reloaded realization nor a
 * patch for the row of a list. The old layer answered them in two shapes chosen by the place of the call,
 * and a public interface needs one answer that every caller can read the same way.
 */
#[DtoType(RealizationDocumentDto::class)]
class Realization extends AbstractController
{
	/**
	 * Lists the realizations, the ones updated last coming first.
	 *
	 * A system shipment - the one an order keeps for its own bookkeeping - is not a realization and never
	 * reaches the answer. The search goes over the number of the shipment alone.
	 *
	 * @restMethod catalogmobile.document.realization.list
	 */
	public function listAction(
		ListRealizationRequest $request,
		RealizationListService $realizationListService,
	): ListResponse
	{
		$fields = $request->select?->getStructuredList() ?? [];
		$pagination = $request->pagination ?? PaginationStructure::create([]);

		$rows = $realizationListService->list(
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
	 * Conducts the realization - that is, marks its shipment as shipped.
	 *
	 * @restMethod catalogmobile.document.realization.conduct
	 */
	public function conductAction(
		DocumentIdRequest $request,
		RealizationActionService $realizationActionService,
	): BooleanResponse
	{
		$realizationActionService->conduct($request->id);

		return new BooleanResponse();
	}

	/**
	 * Cancels the realization - that is, takes the mark of a shipped shipment off.
	 *
	 * @restMethod catalogmobile.document.realization.cancel
	 */
	public function cancelAction(
		DocumentIdRequest $request,
		RealizationActionService $realizationActionService,
	): BooleanResponse
	{
		$realizationActionService->cancel($request->id);

		return new BooleanResponse();
	}

	/**
	 * Removes the realization - that is, takes the mark of a realization off the shipment.
	 *
	 * The shipment of the order usually stays where it was: the document leaves the realizations and the
	 * delivery behind it is kept. A shipment the CRM has nothing left to keep it for goes with the mark:
	 * one of the empty delivery service, and the only realization of an order bound to the trading
	 * platform of the realizations and carrying no payment - the latter takes its order along with it.
	 *
	 * @restMethod catalogmobile.document.realization.delete
	 */
	public function deleteAction(
		DeleteDocumentRequest $request,
		RealizationActionService $realizationActionService,
	): DeleteResponse
	{
		$request->assertNoFilter();

		$realizationActionService->delete($request->id);

		return new DeleteResponse();
	}
}
