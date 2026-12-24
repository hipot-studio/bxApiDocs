<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;
use Bitrix\AiAssistant\Request\Service\Authentication\JwtUserAuthenticator;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

class BitrixMcpAuthorization extends Base
{
	private const UNAUTHORIZED_CODE = 10401;
	private const FORBIDDEN_CODE = 10403;
	private JwtUserAuthenticator $jwtUserAuthenticator;

	public function __construct()
	{
		parent::__construct();
		// This legacy Engine surface stays on the pre-existing cloud JWT contract. Local box
		// MCP tokens are intentionally accepted only by POST /mcp/server/.
		$this->jwtUserAuthenticator = ServiceLocator::getInstance()->get(JwtUserAuthenticator::class);
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		try
		{
			$token = $this->getTokenFromHeaders();
		}
		catch (InvalidArgumentException)
		{
			$this->addError(new Error(
				'Unauthorized',
				self::UNAUTHORIZED_CODE,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		try
		{
			$authenticatedUser = $this->authenticateJwt($token);
		}
		catch (InvalidArgumentException $e)
		{
			$this->addError(new Error(
				'Forbidden ' . $e->getMessage(),
				self::FORBIDDEN_CODE,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		$action = $this->getAction();
		$arguments = $action->getArguments();
		$action->setArguments(array_merge($arguments, ['authenticatedUser' => $authenticatedUser]));

		return null;
	}

	protected function authenticateJwt(string $token): \Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto
	{
		return $this->jwtUserAuthenticator->authenticateUser($token);
	}

	/**
	 * @return string
	 * @throws InvalidArgumentException
	 */
	protected function getTokenFromHeaders(): string
	{
		$authHeader = $this->getAuthorizationHeader();
		if (!is_string($authHeader) || !str_starts_with($authHeader, 'Bearer '))
		{
			throw new InvalidArgumentException('Invalid authorization header format');
		}
		$token = substr($authHeader, strlen('Bearer '));
		if ($token === '')
		{
			throw new InvalidArgumentException('Empty token');
		}

		return $token;
	}

	/**
	 * @return string|null
	 * @throws InvalidArgumentException
	 */
	protected function getAuthorizationHeader(): ?string
	{
		$context = Context::getCurrent();
		if (!$context)
		{
			throw new InvalidArgumentException('Unauthenticated');
		}

		$auth = $context->getRequest()->getHeader('Authorization');
		if (!$auth)
		{
			$auth = $context->getServer()->get('REMOTE_USER');
		}

		return $auth;
	}
}
