<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Catalog\Access\Model\StoreDocument;
use Bitrix\Catalog\Access\Permission\PermissionDictionary;
use Bitrix\Catalog\StoreDocumentTable;
use Bitrix\Crm\Order\Internals\ShipmentRealizationTable;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Sale\Internals\ShipmentItemStoreTable;
use Bitrix\Sale\Internals\ShipmentTable;

/**
 * The only place where the V3 layer talks to the catalog access controller.
 */
final class AccessSupport
{
	private const REALIZATION_REFERENCE = 'SHIPMENT_REALIZATION';

	public function assertCatalogRead(): void
	{
		if (!$this->getAccessController()->check(ActionDictionary::ACTION_CATALOG_READ))
		{
			throw new AccessDeniedException();
		}
	}

	public function hasInventoryManagementAccess(): bool
	{
		return $this->getAccessController()->check(ActionDictionary::ACTION_INVENTORY_MANAGEMENT_ACCESS);
	}

	public function canViewDocumentType(string $documentType): bool
	{
		return $this->getAccessController()->checkByValue(
			ActionDictionary::ACTION_STORE_DOCUMENT_VIEW,
			$documentType,
		);
	}

	public function canViewPurchasePrice(): bool
	{
		return $this->getAccessController()->check(ActionDictionary::ACTION_PRODUCT_PURCHASE_INFO_VIEW);
	}

	public function canViewStore(int $storeId): bool
	{
		return $this->getAccessController()->checkByValue(
			ActionDictionary::ACTION_STORE_VIEW,
			(string)$storeId,
		);
	}

	/**
	 * Ids of the stores the user is allowed to see.
	 *
	 * @return int[]|null null when every store is allowed, an empty array when none is.
	 */
	public function getViewableStoreIds(): ?array
	{
		$values = $this->getAccessController()->getPermissionValue(ActionDictionary::ACTION_STORE_VIEW);
		if (!is_array($values) || $values === [])
		{
			return [];
		}

		$storeIds = [];
		foreach ($values as $value)
		{
			// The mark of "every store" is a value of the permission, the same one for an administrator
			// and for anyone else. The cast only keeps that reading independent of how it is carried.
			if ((int)$value === PermissionDictionary::VALUE_VARIATION_ALL)
			{
				return null;
			}

			$storeId = (int)$value;
			if ($storeId > 0)
			{
				$storeIds[] = $storeId;
			}
		}

		return $storeIds;
	}

	public function canAddProduct(): bool
	{
		return $this->getAccessController()->check(ActionDictionary::ACTION_PRODUCT_ADD);
	}

	public function canEditProduct(): bool
	{
		return $this->getAccessController()->check(ActionDictionary::ACTION_PRODUCT_EDIT);
	}

	/**
	 * The right to add a product, asked before the product is touched.
	 *
	 * The catalog asks the same right itself, deeper down and together with the right to the section of
	 * the information block. Neither of those goes away: this one only moves the refusal to the boundary,
	 * where nothing has been read yet.
	 */
	public function assertProductAdd(): void
	{
		if (!$this->canAddProduct())
		{
			throw new AccessDeniedException();
		}
	}

	/**
	 * The right to change a product, asked before the trade offer is looked up - otherwise the answer
	 * "no such offer" would tell an outsider that the offer exists.
	 */
	public function assertProductEdit(): void
	{
		if (!$this->canEditProduct())
		{
			throw new AccessDeniedException();
		}
	}

	public function canEditPrice(): bool
	{
		return $this->getAccessController()->check(ActionDictionary::ACTION_PRICE_EDIT);
	}

	/**
	 * The right of the information block over one of its elements.
	 *
	 * The rights of the catalog are held by the whole of it at once, and the ones asked here are held by a
	 * single element, so neither stands for the other: a role reading the catalog still reads only the
	 * elements it is let into. The catalog asks about these itself, deeper down, but it does so after it
	 * has read the element out - and answers a refusal there differently from a missing element, by which
	 * the two are told apart. Asking before the reading is what lets them answer alike.
	 *
	 * The element of a trade offer is asked about through the product it belongs to: that is the element
	 * the catalog gates by, and an offer of a product closed to the caller is closed with it.
	 */
	public function canReadElement(int $iblockId, int $elementId): bool
	{
		return self::hasElementRight($iblockId, $elementId, 'element_read');
	}

	public function canEditElement(int $iblockId, int $elementId): bool
	{
		return self::hasElementRight($iblockId, $elementId, 'element_edit');
	}

	/**
	 * An element named by neither its block nor its number is no element, and no right is held over it.
	 */
	private static function hasElementRight(int $iblockId, int $elementId, string $right): bool
	{
		if ($iblockId <= 0 || $elementId <= 0)
		{
			return false;
		}

		return \CIBlockElementRights::UserHasRightTo($iblockId, $elementId, $right);
	}

	public function canModifyStore(): bool
	{
		return $this->getAccessController()->check(ActionDictionary::ACTION_STORE_MODIFY);
	}

	/**
	 * Level one of the list access model: admission to the method itself.
	 *
	 * Admission is granted when at least one of the requested types is allowed, and the answer is then
	 * narrowed down to the allowed types by the query filters of {@see getAccessFilters()}. Asking for two
	 * types while holding the right to one is therefore an answer without the documents of the other type,
	 * not a refusal. An empty list of types is turned down by the request itself, as the incomplete request
	 * it is; the same case is refused here as well, so that a caller of the service is never let through
	 * with nothing checked.
	 */
	public function assertDocumentListAccess(array $documentTypes): void
	{
		$this->assertInventoryAccess();

		foreach ($documentTypes as $documentType)
		{
			if ($this->canViewDocumentType((string)$documentType))
			{
				return;
			}
		}

		throw new AccessDeniedException();
	}

	/**
	 * An empty document id means an unsaved document: there is nothing to check yet.
	 * A foreign document answers exactly as a missing one, so that the check itself
	 * cannot be used to discover other people's documents.
	 *
	 * Access to the stores the document works with is not asked, here as in
	 * {@see assertDocumentActionAccess()} and everywhere else this model is used: the right is held by
	 * the type of the document alone. A realization is no exception, even though the stores its rows
	 * leave are there to be read - it is asked no more of than a store document is.
	 */
	public function assertDocumentModifyAccess(?int $documentId, ?string $documentType): void
	{
		if ($documentId === null || $documentId <= 0)
		{
			return;
		}

		$document = $this->loadDocument($documentId, $documentType);
		if (
			$document === null
			|| !$this->getAccessController()->check(ActionDictionary::ACTION_STORE_DOCUMENT_MODIFY, $document)
		)
		{
			throw new EntityNotFoundException($documentId);
		}
	}

	/**
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function assertDocumentConductAccess(int $documentId): void
	{
		$this->assertDocumentActionAccess(ActionDictionary::ACTION_STORE_DOCUMENT_CONDUCT, $documentId);
	}

	/**
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function assertDocumentCancelAccess(int $documentId): void
	{
		$this->assertDocumentActionAccess(ActionDictionary::ACTION_STORE_DOCUMENT_CANCEL, $documentId);
	}

	/**
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function assertDocumentDeleteAccess(int $documentId): void
	{
		$this->assertDocumentActionAccess(ActionDictionary::ACTION_STORE_DOCUMENT_DELETE, $documentId);
	}

	/**
	 * @throws AccessDeniedException
	 */
	public function assertRealizationConductAccess(): void
	{
		$this->assertRealizationActionAccess(ActionDictionary::ACTION_STORE_DOCUMENT_CONDUCT);
	}

	/**
	 * @throws AccessDeniedException
	 */
	public function assertRealizationCancelAccess(): void
	{
		$this->assertRealizationActionAccess(ActionDictionary::ACTION_STORE_DOCUMENT_CANCEL);
	}

	/**
	 * @throws AccessDeniedException
	 */
	public function assertRealizationDeleteAccess(): void
	{
		$this->assertRealizationActionAccess(ActionDictionary::ACTION_STORE_DOCUMENT_DELETE);
	}

	/**
	 * The right to an operation over a single store document is resolved by the type of that document,
	 * read from the database rather than taken from the request.
	 *
	 * A document the caller may not touch answers exactly as a document that is not there: the answers of
	 * the two are what would otherwise tell an outsider that a document of that number exists at all. The
	 * right to the operation is asked after the admission above, so a caller holding none of the rights of
	 * the inventory is still refused by rights rather than answered about a document.
	 *
	 * Access to the store the document works with is not asked, here as everywhere else this model is used:
	 * the right to the type of the document is the whole of the check the catalog makes over a single one.
	 *
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	private function assertDocumentActionAccess(string $action, int $documentId): void
	{
		$this->assertInventoryAccess();

		$document = StoreDocument::createFromId($documentId);
		if (
			$document->getType() === null
			|| !$this->getAccessController()->check($action, $document)
		)
		{
			throw new EntityNotFoundException($documentId);
		}
	}

	/**
	 * A realization has one type and always the same one, so the right to an operation over it is asked
	 * by that type alone - before the shipment behind the id is touched.
	 *
	 * @throws AccessDeniedException
	 */
	private function assertRealizationActionAccess(string $action): void
	{
		$this->assertInventoryAccess();

		if (!$this->getAccessController()->checkByValue($action, StoreDocumentTable::TYPE_SALES_ORDERS))
		{
			throw new AccessDeniedException();
		}
	}

	/**
	 * Admission to the documents of the inventory, asked before any right over a document of theirs.
	 *
	 * Reading the catalog, working with the inventory and operating on a document of a type are three
	 * rights of the catalog that imply one another in neither direction: a role may carry the right to
	 * conduct a document and no access to the catalog at all. Neither the command of the module nor the
	 * domain calls of the catalog behind it ask about the first two, so this is the only place they are
	 * asked in.
	 *
	 * @throws AccessDeniedException
	 */
	private function assertInventoryAccess(): void
	{
		$this->assertCatalogRead();

		if (!$this->hasInventoryManagementAccess())
		{
			throw new AccessDeniedException();
		}
	}

	/**
	 * A realization is a shipment of an order marked as one and kept out of the bookkeeping of the order.
	 * Both halves are asked for: the mark of the realization is put on the shipment an order keeps for
	 * itself as well, and such a shipment is no document of this resource - the list of the realizations
	 * reads by these very two conditions.
	 *
	 * Everywhere a realization is addressed by its id, this is what the id must name.
	 *
	 * The stores of the realization are asked about together with its existence, and a refusal of either
	 * is the same answer: the rights of the catalog over a realization are held by its type alone, so the
	 * stores its rows are written off from are the only thing that tells one realization from another. Were
	 * the two answered apart, a caller admitted to the type would read the numbers of the shipments off the
	 * difference. This is the same fold {@see assertDocumentActionAccess()} makes for a store document.
	 *
	 * @throws EntityNotFoundException
	 */
	public function assertRealizationAccess(int $shipmentId): void
	{
		if (!self::isRealization($shipmentId) || !$this->canViewRealizationStores($shipmentId))
		{
			throw new EntityNotFoundException($shipmentId);
		}
	}

	/**
	 * A realization is admitted by one store of its rows, not by all of them - the way the CRM admits it
	 * when it comes to write the shipment off. A shipment whose rows name no store at all is left alone:
	 * there is nothing to hold a right over, and the CRM reads such a shipment the same way.
	 */
	private function canViewRealizationStores(int $shipmentId): bool
	{
		$storeIds = self::loadRealizationStoreIds($shipmentId);
		if ($storeIds === [])
		{
			return true;
		}

		$viewableStoreIds = $this->getViewableStoreIds();

		return $viewableStoreIds === null || array_intersect($storeIds, $viewableStoreIds) !== [];
	}

	/**
	 * Stores the rows of a shipment are written off from, each named once however many rows name it.
	 *
	 * @return int[]
	 */
	private static function loadRealizationStoreIds(int $shipmentId): array
	{
		$storeIds = [];
		$rows = ShipmentItemStoreTable::getList([
			'select' => ['STORE_ID'],
			'filter' => [
				'=ORDER_DELIVERY_BASKET.ORDER_DELIVERY_ID' => $shipmentId,
				'>STORE_ID' => 0,
			],
			'group' => ['STORE_ID'],
		]);
		while ($row = $rows->fetch())
		{
			$storeIds[] = (int)$row['STORE_ID'];
		}

		return $storeIds;
	}

	/**
	 * A portal without sales or without the CRM has no realizations at all, so no id names one there.
	 */
	private static function isRealization(int $shipmentId): bool
	{
		if (!Loader::includeModule('sale') || !Loader::includeModule('crm'))
		{
			return false;
		}

		$row = ShipmentTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=ID' => $shipmentId,
				'=SYSTEM' => 'N',
				'=' . self::REALIZATION_REFERENCE . '.IS_REALIZATION' => 'Y',
			],
			'runtime' => [
				new Reference(
					self::REALIZATION_REFERENCE,
					ShipmentRealizationTable::class,
					Join::on('this.ID', 'ref.SHIPMENT_ID'),
					['join_type' => 'INNER'],
				),
			],
		]);

		return $row !== null;
	}

	/**
	 * Level two of the list access model: query filters built by the catalog domain layer. An empty filter
	 * is not added at all, so an administrator gets no extra conditions in the query.
	 *
	 * The filters are never rewritten here: the store subquery of the catalog keeps a document with no rows
	 * visible, and a hand-written condition would quietly lose that.
	 */
	public function getAccessFilters(string $entityName): array
	{
		$result = [];

		$actions = [
			ActionDictionary::ACTION_STORE_DOCUMENT_VIEW,
			ActionDictionary::ACTION_STORE_VIEW,
		];
		foreach ($actions as $action)
		{
			$filter = $this->getAccessController()->getEntityFilter($action, $entityName);
			if (!empty($filter))
			{
				$result[] = $filter;
			}
		}

		return $result;
	}

	/**
	 * The type of a store document is read from the database, not taken from the request:
	 * the access rule resolves the permission by document type.
	 *
	 * A realization carries its type in the address of the resource rather than in a column, so the id is
	 * asked about instead: an id that names no realization names no document, exactly as a number that no
	 * store document was ever written under.
	 */
	private function loadDocument(int $documentId, ?string $documentType): ?StoreDocument
	{
		if ($documentType === StoreDocumentTable::TYPE_SALES_ORDERS)
		{
			return self::isRealization($documentId)
				? StoreDocument::createForSaleRealization($documentId)
				: null
			;
		}

		$document = StoreDocument::createFromArray(['ID' => $documentId]);

		return $document->getType() === null ? null : $document;
	}

	private function getAccessController(): AccessController
	{
		return AccessController::getCurrent();
	}
}
