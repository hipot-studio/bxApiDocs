<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Web\Http;
use Bitrix\Main\Web\HttpClient;
use Psr\Http\Message\RequestInterface;

/**
 * HTTP client of the saved document download. Behaves as the stock client and additionally keeps the
 * handler of the current request, so a refused download can still name the HTTP status that cURL
 * received when the body was lost before its first byte and no response object was built.
 */
final class SavedDownloadHttpClient extends HttpClient
{
	private ?Http\Handler $currentHandler = null;

	public function query($method, $url, $entityBody = null)
	{
		$this->currentHandler = null;

		return parent::query($method, $url, $entityBody);
	}

	/**
	 * The status line the transport received for the current request, or null when it is unknown.
	 */
	public function getTransportStatus(): ?int
	{
		if (!$this->currentHandler instanceof Http\Curl\Handler)
		{
			return null;
		}
		$status = curl_getinfo($this->currentHandler->getHandle(), CURLINFO_RESPONSE_CODE);

		return is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
	}

	protected function createHandler(RequestInterface $request, bool $async = false)
	{
		$handler = parent::createHandler($request, $async);
		$this->currentHandler = $handler;

		return $handler;
	}
}
