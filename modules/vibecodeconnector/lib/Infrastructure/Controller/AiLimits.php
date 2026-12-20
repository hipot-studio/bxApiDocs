<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Controller;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Result;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\ResetTransportResult;
use Bitrix\Vibecodeconnector\Public\Command\AiLimits\ResetCommand;
use Bitrix\Vibecodeconnector\Public\Command\AiLimits\MarkOnboardingSeenCommand;
use Bitrix\Vibecodeconnector\Public\Command\AiLimits\ResetCommandHandler;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Request;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\CompanyUsagePresenter;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsPageProvider;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUsageProvider;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\AiLimitsOperationSelector;

final class AiLimits extends Controller
{
	private readonly AiLimitsPageProvider $pageProvider;
	private readonly MarkOnboardingSeenCommand $onboardingCommand;

	public function __construct(
		?Request $request = null,
		?AiLimitsPageProvider $pageProvider = null,
		private readonly ResetCommandHandler $resetHandler = new ResetCommandHandler(),
		?MarkOnboardingSeenCommand $onboardingCommand = null,
		private ?AiLimitsUsageProvider $usageProvider = null,
	)
	{
		$this->pageProvider = $pageProvider ?? new AiLimitsPageProvider();
		$this->onboardingCommand = $onboardingCommand ?? new MarkOnboardingSeenCommand();
		parent::__construct($request);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new HttpMethod([HttpMethod::METHOD_POST]),
		];
	}

	public function personalAction(string $refresh = 'N'): ?array
	{
		return $this->read(fn(): array => $this->pageProvider->personal($refresh === 'Y')->toArray());
	}

	public function companyAction($refresh = 'N'): ?array
	{
		if (!is_string($refresh) || !in_array($refresh, ['N', 'Y'], true))
		{
			$this->addError(new Error('Invalid company refresh parameter', 'BAD_PARAMS'));

			return null;
		}

		return $this->read(fn(): array => $this->pageProvider->companyPage($refresh === 'Y'));
	}

	public function companyUsageAction($windowId = null, $refresh = 'N'): ?array
	{
		if (!is_string($windowId) || !in_array($windowId, ['day', 'week', 'month'], true)
			|| !is_string($refresh) || !in_array($refresh, ['N', 'Y'], true))
		{
			$this->addError(new Error('Invalid company usage parameters', 'BAD_PARAMS'));

			return null;
		}

		return $this->read(function () use ($windowId, $refresh): array {
			$provider = $this->usageProvider ??= ServiceLocator::getInstance()->get(AiLimitsUsageProvider::class);
			$usage = $provider->forCompany($windowId, $refresh === 'Y');

			return (new CompanyUsagePresenter())->toArray($usage);
		});
	}

	public function markOnboardingSeenAction(): ?array
	{
		return $this->result($this->onboardingCommand->run());
	}

	public function notifyAdminAction($requestId = null): ?array
	{
		if (!is_string($requestId))
		{
			$this->addError(new Error('Invalid request ID', 'BAD_PARAMS'));
			return null;
		}

		return $this->result((new \Bitrix\Vibecodeconnector\Public\Command\AiLimits\NotifyAdminCommand(
			$requestId, $this->pageProvider,
		))->run());
	}

	public function resetPersonalAction(
		$requestId = null,
		$expectedWindows = null,
		$expectedRevision = null,
		$requestPortalKey = null,
	): ?array
	{
		return $this->reset('personal', $requestId, $expectedWindows, $expectedRevision, $requestPortalKey);
	}

	public function resetCompanyAction(
		$requestId = null,
		$expectedWindows = null,
		$expectedRevision = null,
		$requestPortalKey = null,
	): ?array
	{
		return $this->reset('company', $requestId, $expectedWindows, $expectedRevision, $requestPortalKey);
	}

	public function operationAction(
		$operationId = null,
		$requestId = null,
		$requestPortalKey = null,
	): ?array
	{
		$selector = array_filter(compact('operationId', 'requestId', 'requestPortalKey'),
			static fn($value): bool => $value !== null);
		try
		{
			$selector = AiLimitsOperationSelector::fromArray($selector)->toArray();
		}
		catch (ArgumentException)
		{
			$this->addError(new Error('Invalid operation selector', 'BAD_PARAMS'));
			return null;
		}

		return $this->result($this->resetHandler->getOperation($selector));
	}

	private function reset(
		string $scope, mixed $requestId, mixed $expectedWindows, mixed $expectedRevision, mixed $requestPortalKey,
	): ?array
	{
		$parameters = compact('requestId', 'expectedWindows', 'expectedRevision');
		if ($requestPortalKey !== null)
		{
			$parameters['requestPortalKey'] = $requestPortalKey;
		}
		try
		{
			$command = $scope === 'personal'
				? ResetCommand::restorePersonal($parameters, $this->resetHandler)
				: ResetCommand::restoreCompany($parameters, $this->resetHandler)
			;

			return $this->result($command->run());
		}
		catch (ArgumentException|CommandValidationException)
		{
			$this->addError(new Error('Invalid reset parameters', 'BAD_PARAMS'));
			return null;
		}
	}

	private function result(Result $result): ?array
	{
		$retryAfter = $result instanceof ResetTransportResult ? $result->getRetryAfter() : null;
		if ($retryAfter !== null)
		{
			Context::getCurrent()->getResponse()->addHeader('Retry-After', $retryAfter);
		}
		foreach ($result->getErrors() as $error)
		{
			$this->addError($error);
			$retry = $error->getCustomData()['retryAfterSeconds'] ?? null;
			if ($retryAfter === null && $error->getCode() === 'RATE_LIMITED' && is_int($retry) && $retry >= 0)
			{
				Context::getCurrent()->getResponse()->addHeader('Retry-After', (string)$retry);
			}
		}

		return $result->isSuccess() ? $result->getData() : null;
	}

	private function read(\Closure $read): ?array
	{
		try
		{
			return $read();
		}
		catch (AccessDeniedException)
		{
			$this->addError(new Error('Access denied', 'ACCESS_DENIED'));

			return null;
		}
	}
}
