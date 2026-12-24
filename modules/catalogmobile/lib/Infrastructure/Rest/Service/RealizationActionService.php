<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\Integration\PullManager;
use Bitrix\Catalog\StoreDocumentTable;
use Bitrix\Crm\Controller\RealizationDocument;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Sale\Repository\ShipmentRepository;

/**
 * Conducting, cancelling and removing a realization.
 *
 * A realization is a shipment of an order marked as one, and everything a shipment does - reserves, rows
 * by store, what may be done to the order behind it - belongs to the CRM and is far too much to repeat
 * here. The controller of the CRM is therefore run whole, through its own pipeline: its actions read the
 * default store and switch automatic reservation off, and both of those happen in the pipeline rather
 * than in the action, so calling the method on the object would silently answer with rows that belong to
 * no store at all.
 *
 * The domain operations of the catalog are never reached from here: a realization and a store document
 * are two different subjects that share nothing but the shape of their list.
 */
final class RealizationActionService
{
	/**
	 * The value the shipment mark of the CRM takes; not a state code of this layer, but the parameter
	 * of the foreign action as it is written there.
	 */
	private const SHIPPED = 'Y';

	private const NOT_SHIPPED = 'N';

	private const NOT_REALIZATION = 'N';

	/**
	 * The refusal by rights of the CRM controller, told apart from its other refusals by its code.
	 *
	 * @see \Bitrix\Crm\Controller\RealizationDocument::REALIZATION_ACCESS_DENIED_ERROR_CODE
	 */
	private const CRM_ACCESS_DENIED_CODE = 'REALIZATION_ACCESS_DENIED';

	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * Conducts the realization - that is, marks its shipment as shipped.
	 *
	 * @throws \Bitrix\Main\LoaderException
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function conduct(int $shipmentId): void
	{
		self::loadModules();

		$this->accessSupport->assertRealizationConductAccess();

		$this->setShipped($shipmentId, self::SHIPPED);
	}

	/**
	 * Cancels the realization - that is, takes the mark of a shipped shipment off.
	 *
	 * @throws \Bitrix\Main\LoaderException
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function cancel(int $shipmentId): void
	{
		self::loadModules();

		$this->accessSupport->assertRealizationCancelAccess();

		$this->setShipped($shipmentId, self::NOT_SHIPPED);
	}

	/**
	 * Removes the realization - that is, hands the shipment to the CRM to take the mark of a realization
	 * off it.
	 *
	 * Usually that is all that happens and the shipment stays where it was. In two cases of its own the
	 * CRM removes more than the mark: a shipment of the empty delivery service is deleted instead of being
	 * unmarked, and the only realization of an order bound to the trading platform of the realizations,
	 * carrying no payment, is removed together with that order.
	 *
	 * Those two are the scenario of the CRM for this very operation, the one its own interface runs, and
	 * they are neither repeated nor worked around here: taking the mark off by the means of the storage
	 * would leave the order of the CRM behind the shipment inconsistent.
	 *
	 * @see \Bitrix\Crm\Controller\RealizationDocument::setRealizationAction()
	 *
	 * @throws \Bitrix\Main\LoaderException
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function delete(int $shipmentId): void
	{
		self::loadModules();

		$this->accessSupport->assertRealizationDeleteAccess();

		$this->runCrmAction('setRealization', $shipmentId, self::NOT_REALIZATION);

		self::notify($shipmentId, deleted: true);
	}

	/**
	 * Sales and CRM are as required here as the catalog is: without them a realization has neither a
	 * shipment to change nor a controller to change it by.
	 *
	 * @throws \Bitrix\Main\LoaderException
	 */
	private static function loadModules(): void
	{
		Loader::requireModule('catalog');
		Loader::requireModule('sale');
		Loader::requireModule('crm');
	}

	/**
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	private function setShipped(int $shipmentId, string $value): void
	{
		$this->runCrmAction('setShipped', $shipmentId, $value);

		self::notify($shipmentId, deleted: false);
	}

	/**
	 * Runs one action of the CRM controller through the full pipeline of the engine.
	 *
	 * The scope of the REST is set on purpose: it is the scope the request actually arrives in, and it
	 * decides which filters of the pipeline apply - the token of a form is not one of them, while the
	 * method of the request and the authorisation still are. Not a single check of the CRM is skipped.
	 *
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	private function runCrmAction(string $actionName, int $shipmentId, string $value): void
	{
		// The address of the method has already chosen the branch, so the id it carries must point at a
		// realization and not at any other shipment - nor at a store document that happens to share the
		// number. A realization whose stores are closed to the caller is answered the same way, and both
		// are answered before a single field is changed: the CRM refuses such a realization too, but it
		// does so in the middle of its own work and by an answer of its own, and the difference between
		// that answer and a missing shipment is what would let the numbers be walked through.
		$this->accessSupport->assertRealizationAccess($shipmentId);

		$controller = new RealizationDocument();
		$controller->setScope(Controller::SCOPE_REST);
		$controller->setCurrentUser(CurrentUser::get());
		$controller->run($actionName, [['id' => $shipmentId, 'value' => $value]]);

		self::translateErrors($controller->getErrors(), $shipmentId);
	}

	/**
	 * The single place where a refusal of the CRM becomes a refusal of this layer.
	 *
	 * A refusal by rights becomes the answer of a realization that is not there, and for one reason: by the
	 * time the CRM is run the rights of this layer have already been asked, and those are the whole of what
	 * the rights of the catalog hold over a realization - they are resolved by the type of the document and
	 * never by the document itself. A refusal coming back from the CRM is therefore about the stores of the
	 * shipment and about nothing else, and telling it apart from a missing shipment would let the numbers of
	 * the shipments be read off the difference. The stores are asked about before the CRM is run as well;
	 * this catches the case the asking cannot see, where the rows of the shipment name no store yet and the
	 * CRM makes them out of the default store as it goes.
	 *
	 * Every other reason the CRM names is carried over as text. The code is left behind on purpose: the
	 * codes of the CRM name reasons - an already shipped document, a shipment with no goods - and never a
	 * field of the request, while the validation answer presents a code as a field.
	 *
	 * @param Error[] $errors
	 *
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	private static function translateErrors(array $errors, int $shipmentId): void
	{
		if ($errors === [])
		{
			return;
		}

		foreach ($errors as $error)
		{
			if ($error->getCode() === self::CRM_ACCESS_DENIED_CODE)
			{
				throw new EntityNotFoundException($shipmentId);
			}
		}

		throw new RequestValidationException(
			array_map(static fn(Error $error): Error => new Error($error->getMessage()), $errors),
		);
	}

	/**
	 * Tells the subscribers that the realization has changed or is gone.
	 *
	 * The CRM sends nothing of the kind for a shipment, so the notification is sent from here, right after
	 * the operation - down to the type of the document put into the payload, by which the client tells a
	 * realization from a store document.
	 *
	 * The two events do not carry the same thing. A change goes through the assembly of the catalog, which
	 * builds the row of the list out of the fields and drops the raw ones; a removal is passed on as it
	 * stands, and its addressees are gathered by the right to read the catalog alone - not by the right to
	 * the store, to the order or to the client of the CRM. So a removal names the document and nothing
	 * else: neither the sum of the delivery, nor the discount, nor the tracking number, nor the comments,
	 * nor the client, nor the responsible reach a subscriber the realization itself is closed to.
	 *
	 * Only the change reads the shipment, and only because it has fields to describe. The removal names
	 * the id it was given: reading the entity for an id the caller already handed over would let an
	 * unreadable shipment cancel the very notification the client removed the row from its list for.
	 */
	private static function notify(int $shipmentId, bool $deleted): void
	{
		if ($deleted)
		{
			self::notifyDeleted($shipmentId);

			return;
		}

		self::notifyUpdated($shipmentId);
	}

	private static function notifyDeleted(int $shipmentId): void
	{
		PullManager::getInstance()->sendDocumentDeletedEvent([
			[
				'id' => $shipmentId,
				'data' => [
					'fields' => [
						'ID' => $shipmentId,
						'DOC_TYPE' => StoreDocumentTable::TYPE_SALES_ORDERS,
					],
				],
			],
		]);
	}

	/**
	 * A shipment that can no longer be read leaves the operation as it was: it has already gone through,
	 * and there is nothing left to describe in the notification.
	 */
	private static function notifyUpdated(int $shipmentId): void
	{
		$shipment = ShipmentRepository::getInstance()->getById($shipmentId);
		if ($shipment === null)
		{
			return;
		}

		$fields = $shipment->getFields()->getValues();
		$fields['DOC_TYPE'] = StoreDocumentTable::TYPE_SALES_ORDERS;

		PullManager::getInstance()->sendDocumentsUpdatedEvent([
			[
				'id' => $shipment->getId(),
				'data' => [
					'fields' => $fields,
				],
			],
		]);
	}
}
