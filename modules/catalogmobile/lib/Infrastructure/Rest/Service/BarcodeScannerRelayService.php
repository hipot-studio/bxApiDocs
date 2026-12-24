<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Main\Loader;
use Bitrix\Pull\Event;

/**
 * Relays a scanned barcode to the private pull channel of the caller.
 *
 * Module id and command are an external contract: the web code of the catalog module
 * listens to them (catalog/install/js/catalog/barcode-scanner).
 */
final class BarcodeScannerRelayService
{
	private const EVENT_MODULE_ID = 'catalog';

	private const EVENT_COMMAND = 'HandleBarcodeScanned';

	/**
	 * Publication is not delivery: a missing listener is not an error, and the result
	 * of the publication itself is not reported either.
	 *
	 * @return bool false only when the pull module is not installed on the portal.
	 */
	public function relay(int $userId, string $sessionId, string $barcode): bool
	{
		if (!Loader::includeModule('pull'))
		{
			return false;
		}

		Event::add($userId, [
			'module_id' => self::EVENT_MODULE_ID,
			'command' => self::EVENT_COMMAND,
			'params' => [
				'id' => $sessionId,
				'barcode' => $barcode,
			],
		]);

		return true;
	}
}
