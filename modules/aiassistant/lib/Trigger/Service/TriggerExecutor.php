<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Dto\TriggerMainInfoDto;
use Bitrix\AiAssistant\Trigger\Repository\AccessRepository;
use Bitrix\AiAssistant\Trigger\Repository\ProgressRepository;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Repository\UserTriggerStateRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\ChatResolutionResult;
use Bitrix\AiAssistant\Trigger\Service\Exception\AccessDeniedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\InvalidRequestException;
use Bitrix\AiAssistant\Trigger\Service\Exception\InitialMessageSendFailedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\TriggerInactiveException;
use Bitrix\AiAssistant\Trigger\Service\Exception\TriggerNotFoundException;
use Bitrix\AiAssistant\Widget\Service\HintService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;

class TriggerExecutor
{
	/**
	 * The optional actionFactory preserves landing's seven-argument named constructor call.
	 * @see landing/tests/codeception/Unit/Integration/AiAssistant/Site/AiSiteChatResolutionContractTest.php
	 */
	public function __construct(
		private readonly TriggerRepository $triggerRepo,
		private readonly AccessRepository $accessRepo,
		private readonly ChatResolutionService $resolver,
		private readonly ProgressRepository $progressRepo,
		private readonly UserTriggerStateRepository $userStateRepo,
		private readonly HintService $hintService,
		private readonly Feature $feature,
		private ?TriggerActionFactory $actionFactory = null,
	) {}

	public function execute(
		string $triggerCode,
		int $userId,
		?string $entityId,
		ChatContextDto $context,
		bool $postInitialMessage = true,
	): ChatResolutionResult {
		if (!$this->feature->isCopilotTriggersEnabled())
		{
			throw new TriggerInactiveException('copilot_triggers feature flag is off');
		}

		$triggerData = $this->triggerRepo->getMainInfoByCode($triggerCode);
		if ($triggerData === null)
		{
			throw new TriggerNotFoundException("No trigger registered for code {$triggerCode}");
		}

		return $this->runFromTriggerData($triggerData, $userId, $entityId, $context, $postInitialMessage);
	}

	public function executeByClass(
		string $triggerClass,
		int $userId,
		?string $entityId,
		ChatContextDto $context,
		bool $postInitialMessage = true,
	): ChatResolutionResult {
		if (!$this->feature->isCopilotTriggersEnabled())
		{
			throw new TriggerInactiveException('copilot_triggers feature flag is off');
		}

		$triggerData = $this->triggerRepo->getMainInfoByClassName($triggerClass);
		if ($triggerData === null)
		{
			throw new TriggerNotFoundException("No trigger registered for {$triggerClass}");
		}

		return $this->runFromTriggerData($triggerData, $userId, $entityId, $context, $postInitialMessage);
	}

	public function markClosedByUser(string $triggerCode, int $userId): void
	{
		$triggerData = $this->triggerRepo->getMainInfoByCode($triggerCode);
		if ($triggerData === null)
		{
			throw new TriggerNotFoundException("No trigger registered for code {$triggerCode}");
		}
		$this->userStateRepo->markClosedByUser($userId, $triggerData->id);
	}

	public function markClosedByProgressId(int $triggerProgressId, int $userId): void
	{
		$triggerId = $this->progressRepo->getTriggerIdByProgressId($triggerProgressId, $userId);
		if ($triggerId === null)
		{
			throw new TriggerNotFoundException("No trigger registered for progressId {$triggerProgressId}");
		}
		$this->userStateRepo->markClosedByUser($userId, $triggerId);
		$this->hintService->clear($userId, $triggerProgressId);
	}

	public function resolveActionByCode(string $triggerCode): BaseAction
	{
		$triggerData = $this->triggerRepo->getMainInfoByCode($triggerCode);
		if ($triggerData === null)
		{
			throw new TriggerNotFoundException("No trigger registered for code {$triggerCode}");
		}

		$this->loadTriggerModule($triggerData);

		$class = $triggerData->classForWork;
		if (!is_subclass_of($class, BaseAction::class))
		{
			throw new TriggerNotFoundException("{$class} is not a BaseAction subclass");
		}

		return $this->getActionFactory()->create($class);
	}

	/**
	 * Validate a trigger for rendering a suggestion chip, without executing it.
	 * Returns the action when the trigger exists, is active and the user has access; otherwise null.
	 */
	public function resolveRenderableAction(string $triggerCode, int $userId): ?BaseAction
	{
		if (!$this->feature->isCopilotTriggersEnabled())
		{
			return null;
		}

		$triggerData = $this->triggerRepo->getMainInfoByCode($triggerCode);
		if (($triggerData === null) || !$triggerData->isActive)
		{
			return null;
		}

		if (!$this->accessRepo->userCanAccess($triggerData->id, $userId))
		{
			return null;
		}

		$class = $triggerData->classForWork;
		if (!is_subclass_of($class, BaseAction::class))
		{
			return null;
		}

		$action = $this->getActionFactory()->create($class);

		return $action->isDirectExecutionAllowed() ? $action : null;
	}

	private function runFromTriggerData(
		TriggerMainInfoDto $triggerData,
		int $userId,
		?string $entityId,
		ChatContextDto $context,
		bool $postInitialMessage = true,
	): ChatResolutionResult {
		$triggerId = $triggerData->id;
		$triggerClass = $triggerData->classForWork;

		if (!$triggerData->isActive)
		{
			throw new TriggerInactiveException("Trigger {$triggerClass} is inactive");
		}

		if (!$this->accessRepo->userCanAccess($triggerId, $userId))
		{
			throw new AccessDeniedException("User {$userId} has no access to trigger {$triggerId}");
		}

		$this->loadTriggerModule($triggerData);

		if (!is_subclass_of($triggerClass, BaseAction::class))
		{
			throw new TriggerNotFoundException("{$triggerClass} is not a BaseAction subclass");
		}

		$actionInstance = $this->getActionFactory()->create($triggerClass);
		if (!$actionInstance->isDirectExecutionAllowed())
		{
			throw new AccessDeniedException("Trigger {$triggerClass} cannot be executed directly");
		}

		$isEntityBound = $actionInstance->isEntityBound();

		if ($isEntityBound && $entityId === null)
		{
			throw new InvalidRequestException('entity_required', 'This trigger requires an entityId');
		}
		if (!$isEntityBound && $entityId !== null)
		{
			throw new InvalidRequestException('entity_not_supported', 'This trigger does not accept an entityId');
		}

		if ($context->existingMessage !== null)
		{
			$result = $this->resolver->postToExistingChat(
				$triggerId,
				$userId,
				$entityId,
				$context,
				$actionInstance,
				$isEntityBound,
			);
		}
		else
		{
			$result = $this->resolver->resolve(
				triggerId: $triggerId,
				userId: $userId,
				entityId: $entityId,
				context: $context,
				action: $actionInstance,
				isEntityBound: $isEntityBound,
				postInitialMessage: $postInitialMessage,
			);
			if ($result->initialMessageSent === false)
			{
				throw new InitialMessageSendFailedException('Failed to send initial trigger message');
			}
		}

		if (!$result->isNew)
		{
			$this->progressRepo->recordReopen($userId, $triggerId);
		}

		return $result;
	}

	private function getActionFactory(): TriggerActionFactory
	{
		if ($this->actionFactory === null)
		{
			$locator = ServiceLocator::getInstance();
			$this->actionFactory = $locator->has(TriggerActionFactory::class)
				? $locator->get(TriggerActionFactory::class)
				: new TriggerActionFactory($locator);
		}

		return $this->actionFactory;
	}

	private function loadTriggerModule(TriggerMainInfoDto $triggerData): void
	{
		if ($triggerData->moduleName === '')
		{
			throw new TriggerNotFoundException("No module registered for trigger {$triggerData->classForWork}");
		}

		try
		{
			$isLoaded = Loader::includeModule($triggerData->moduleName);
		}
		catch (LoaderException)
		{
			$isLoaded = false;
		}

		if (!$isLoaded)
		{
			throw new TriggerNotFoundException(
				"Module {$triggerData->moduleName} is not available for trigger {$triggerData->classForWork}"
			);
		}
	}
}
