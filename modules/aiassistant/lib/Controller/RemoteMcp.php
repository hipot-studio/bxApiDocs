<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\BitrixMcpAuthorization;
use Bitrix\AiAssistant\Controller\Filter\BitrixMcpSettingFilter;
use Bitrix\AiAssistant\Controller\Filter\RemoteMcpSubscriptionFilter;
use Bitrix\AiAssistant\Controller\Filter\BitrixMcpFeatureFilter;
use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;
use Bitrix\AiAssistant\Exceptions\ObjectNotFoundException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\ContentType;
use Bitrix\Main\SystemException;
use Throwable;

class RemoteMcp extends BaseMcp
{
	protected function getDefaultPreFilters(): array
	{
		return [
			new ContentType([ContentType::JSON]),
			new BitrixMcpFeatureFilter(),
			new BitrixMcpSettingFilter(),
			new RemoteMcpSubscriptionFilter(),
			new BitrixMcpAuthorization(),
			new CloseSession(),
		];
	}

	public function configureActions(): array
	{
		return [
			'listTools' => [
				'-prefilters' => [
					ContentType::class,
					BitrixMcpSettingFilter::class,
					RemoteMcpSubscriptionFilter::class,
				],
			],
		];
	}

	public function listToolsAction(AuthenticatedUserDto $authenticatedUser, string $moduleId): array
	{
		$this->assertClaimAllowsModuleId($authenticatedUser->mcpClaim, $moduleId);

		return $this->handleListTools($authenticatedUser->id, $moduleId);
	}

	public function callToolAction(AuthenticatedUserDto $authenticatedUser, string $moduleId, string $name, array $arguments = []): array
	{
		$this->assertClaimAllowsModuleId($authenticatedUser->mcpClaim, $moduleId);

		try
		{
			$result = $this->handleCallTool($authenticatedUser->id, $moduleId, $name, $arguments);

			if ($this->hasErrors())
			{
				foreach ($this->getErrors() as $error)
				{
					$errorExceptionClassName = $error->getCustomData()['exceptionClass'] ?? null;
					if ($errorExceptionClassName)
					{
						$this->analyticsService->sendRemoteMcpCallErrorEvent(
							$name,
							$errorExceptionClassName,
							$authenticatedUser->id,
						);
					}
				}
			}
			else
			{
				$this->analyticsService->sendRemoteMcpCallSuccessEvent($name, $authenticatedUser->id);
			}

			return $result;
		}
		catch (Throwable $throwable)
		{
			$this->analyticsService->sendRemoteMcpCallErrorEvent(
				$name,
				$this->getErrorCode($throwable::class),
				$authenticatedUser->id,
			);

			throw $throwable;
		}
	}

	/**
	 * The token claim is the only scope boundary of this controller, so the requested moduleId has to
	 * be exactly the one the token was issued for: the MCP service always sends the claim as a whole,
	 * and a subset would only widen what a narrow token can reach.
	 *
	 * @throws AccessDeniedException
	 */
	private function assertClaimAllowsModuleId(?string $claim, string $moduleId): void
	{
		// Every token that can reach this controller carries the claim: the MCP service refuses to
		// proxy a request without it. A claimless token here is a token of another kind.
		if ($claim === null)
		{
			throw new AccessDeniedException('Token has no MCP claim');
		}

		$allowedModuleId = $this->parser->isDynamic($claim) ? $claim : $this->parser->expandShort($claim);

		if ($allowedModuleId !== $moduleId)
		{
			throw new AccessDeniedException('Module id is not allowed by the token claim');
		}
	}

	private function getErrorCode(string $exceptionClassName): string
	{
		return match ($exceptionClassName)
		{
			SystemException::class => 'system_error',
			ObjectNotFoundException::class => 'tool_not_found',
			AccessDeniedException::class => 'access_denied',
			ValidationException::class => 'validation_error',
			InvalidArgumentException::class => 'invalid_argument',
			default => $exceptionClassName,
		};
	}

}
