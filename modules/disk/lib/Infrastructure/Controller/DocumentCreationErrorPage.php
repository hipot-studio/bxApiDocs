<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Controller;

use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\HttpResponse;

final class DocumentCreationErrorPage
{
	public static function forRequest(HttpRequest $request, ?Error $error): ?HttpResponse
	{
		if (
			$error === null
			|| !in_array($request->getRequestMethod(), [HttpMethod::METHOD_GET, HttpMethod::METHOD_POST], true)
			|| $request->isAjaxRequest()
			|| preg_match('~(?:^|,)\s*text/html\s*(?=[;,]|$)~i', (string)$request->getHeader('Accept')) !== 1
		)
		{
			return null;
		}

		$fetchMode = $request->getHeader('Sec-Fetch-Mode');
		if ($fetchMode !== null && $fetchMode !== 'navigate')
		{
			return null;
		}

		$content = $GLOBALS['APPLICATION']->includeComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'RETURN_CONTENT' => true,
				'POPUP_COMPONENT_NAME' => 'bitrix:ui.info.error',
				'POPUP_COMPONENT_PARAMS' => [
					'TITLE' => $error->getMessage(),
					'DESCRIPTION' => '',
				],
				'PLAIN_VIEW' => true,
				'IFRAME_MODE' => true,
				'PREVENT_LOADING_WITHOUT_IFRAME' => false,
				'USE_PADDING' => false,
			],
		);

		return (new HttpResponse())->setContent($content);
	}
}
