<?php
declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\Controller\SubjectAwareController;
use Bitrix\AiAssistant\Core\Helper\GuestUserHelper;
use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Security\Sign\BadSignatureException;

class McpProxyAuthorization extends Base
{
	private RequestSignerService $requestSignerService;

	public function __construct()
	{
		parent::__construct();
		$this->requestSignerService = ServiceLocator::getInstance()->get(RequestSignerService::class);
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		$signedUserId = $this->requestSignerService->getSignedIdFromHeader();

		if (empty($signedUserId))
		{
			$this->addError(new Error(
				'Unauthorized',
				401,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		try
		{
			$subject = $this->requestSignerService->unsignSubject($signedUserId);
		}
		catch (BadSignatureException)
		{
			$this->addError(new Error(
				'Unauthorized',
				401,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		if ($subject->userId <= 0)
		{
			$this->addError(new Error(
				'Unauthorized',
				401,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		// The signature is valid for chat guests too, but tools and portal context are issued
		// for a portal user only, so the whole signed proxy surface stays closed for a guest.
		if (!$this->isMcpAllowed($subject->userId))
		{
			// Engine keeps the error code in the JSON body only, so the HTTP status is set explicitly
			// the same way ActionFilter\Authentication does it.
			Context::getCurrent()->getResponse()->setStatus(403);

			$this->addError(new Error(
				'Forbidden',
				403,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		$action = $this->getAction();
		$controller = $action->getController();
		if ($controller instanceof SubjectAwareController)
		{
			// The controller keeps transport metadata separate from payload exposed to tools.
			$controller->setRequestSubject($subject->payload === [] ? null : $subject);
		}

		$arguments = $action->getArguments();
		$action->setArguments(array_merge($arguments, ['authenticatedUser' => new AuthenticatedUserDto($subject->userId)]));

		return null;
	}

	protected function isMcpAllowed(int $userId): bool
	{
		return GuestUserHelper::isMcpAllowed($userId);
	}
}
