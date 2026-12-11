<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Psr\Http\Message\RequestInterface;

final class SavedDownloadHttpClient extends ProtocolHttpClient
{
	protected function createCurlHandler(RequestInterface $request, bool $async)
	{
		return $this->createSavedDownloadCurlHandler($request, $async);
	}
}
