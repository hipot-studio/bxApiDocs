<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

class RequestParametersFilter extends Base
{
	private const HTTP_CODE_FORBIDDEN = 403;

	public function onBeforeAction(Event $event): ?EventResult
	{
		$request = $this->action->getController()->getRequest();

		$signerService = $this->getRequestSigner();
		if ($signerService === null)
		{
			$this->addError(new Error(
				'Signer service not available',
				self::HTTP_CODE_FORBIDDEN,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		$headerName = $signerService->getHeaderName();
		$signedUserId = $request->getHeader($headerName);

		$requestBody = $request->getJsonList()->toArray();
		if (!$signedUserId && isset($requestBody[$headerName]))
		{
			$signedUserId = $requestBody[$headerName];
		}

		if ($signedUserId === null || !is_string($signedUserId) || trim($signedUserId) === '')
		{
			$this->addError(new Error(
				'Missing or invalid signed user credentials',
				self::HTTP_CODE_FORBIDDEN,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		$signedContextId = $requestBody['contextId'] ?? null;
		if ($signedContextId === null || !is_string($signedContextId) || trim($signedContextId) === '')
		{
			$this->addError(new Error(
				'Missing or invalid contextId in request',
				self::HTTP_CODE_FORBIDDEN,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		if (!$this->verifySignatures($signerService, $signedUserId, $signedContextId))
		{
			$this->addError(new Error(
				'Invalid credentials',
				self::HTTP_CODE_FORBIDDEN,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		return null;
	}

	private function verifySignatures(
		RequestSignerService $signerService,
		string $signedUserId,
		string $signedContextId
	): bool
	{
		try
		{
			$signerService->unsign($signedUserId);
			$signerService->unsignSessionId($signedContextId);

			return true;
		}
		catch (\Bitrix\Main\Security\Sign\BadSignatureException)
		{
			return false;
		}
	}

	private function getRequestSigner(): ?RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}
}
