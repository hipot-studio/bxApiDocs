<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Wizard;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardProductDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\AddWizardProductRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\GetWizardConfigRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\UpdateWizardProductRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\ProductWizardService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;

/**
 * The product of the wizard is the entity of this resource, so it is the one the resource is typed by.
 * The method of the configuration answers with dictionaries instead, and keeps the name the clients of
 * the resource already call it by.
 */
#[DtoType(WizardProductDto::class)]
class Product extends AbstractController
{
	/**
	 * Dictionaries the product wizard draws its steps with.
	 *
	 * The mode of the wizard is a choice of two, and an unknown one is refused: the old layer took any
	 * mode and answered it with permissions alone, which reads as a working call with no dictionaries.
	 *
	 * @restMethod catalogmobile.wizard.product.get
	 */
	public function getAction(
		GetWizardConfigRequest $request,
		ProductWizardService $wizardService,
	): GetResponse
	{
		return new GetResponse($wizardService->getConfig($request->wizardType));
	}

	/**
	 * Creates a product out of the fields the wizard has collected.
	 *
	 * @restMethod catalogmobile.wizard.product.add
	 */
	public function addAction(
		AddWizardProductRequest $request,
		ProductWizardService $wizardService,
	): GetResponse
	{
		return new GetResponse(
			$this->getDtoMapper()->mapOne($wizardService->addProduct($request->fields)),
		);
	}

	/**
	 * Changes a product the wizard has already saved.
	 *
	 * The identifier is the one of the trade offer: the old layer read zero as a request to create one
	 * more product, and here the two are told apart by the address of the method.
	 *
	 * @restMethod catalogmobile.wizard.product.update
	 */
	public function updateAction(
		UpdateWizardProductRequest $request,
		ProductWizardService $wizardService,
	): GetResponse
	{
		return new GetResponse(
			$this->getDtoMapper()->mapOne($wizardService->updateProduct($request->id, $request->fields)),
		);
	}
}
