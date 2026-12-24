<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\BarcodeScannedEventDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\BarcodeScannerRelayService;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;

Loc::loadMessages(__FILE__);

#[DtoType(BarcodeScannedEventDto::class)]
class BarcodeScanner extends AbstractController
{
	public function sendScannedAction(AddRequest $request, BarcodeScannerRelayService $relayService): GetResponse
	{
		$this->getAccessSupport()->assertCatalogRead();

		/** @var BarcodeScannedEventDto $event */
		$event = $request->fields->convertToDto(RequiredGroup::Add->value);

		if (!$relayService->relay($this->getCurrentUserId(), $event->id, $event->barcode))
		{
			throw new RequestValidationException([
				new Error(
					(string)Loc::getMessage(
						'CATALOGMOBILE_INFRASTRUCTURE_REST_CONTROLLER_BARCODE_SCANNER_ERROR_PULL_NOT_INSTALLED',
					),
				),
			]);
		}

		return new GetResponse($event);
	}
}
