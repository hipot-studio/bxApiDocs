<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AI\Engine\Cloud\GigaChat;
use Bitrix\AI\Engine\Cloud\YandexGPT;
use Bitrix\AiAssistant\Context\ContextProvider;
use Bitrix\AiAssistant\Context\Dto\ContextDataDto;
use Bitrix\AiAssistant\Context\Dto\ContextEntityDescriptorDto;
use Bitrix\AiAssistant\Context\Dto\MessageContextDto;
use Bitrix\AiAssistant\Context\ProfileManager;
use Bitrix\AiAssistant\Controller\Filter\McpProxyAuthorization;
use Bitrix\AiAssistant\DataProviders\AgentMemoryProvider;
use Bitrix\AiAssistant\DataProviders\AgentPlanProvider;
use Bitrix\AiAssistant\Definition\DefinitionProvider;
use Bitrix\AiAssistant\Definition\Dto\PromptSetupDto;
use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\ContentType;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Error;
use Bitrix\AI\Engine\Cloud\ChatGPT;
use Bitrix\Main\Loader;
use LogicException;

class Context extends JsonController
{
	public function configureActions(): array
	{
		return [
			'getAgentPlan' => [
				'-prefilters' => [
					ContentType::class,
				],
			],
			'getAgentMemory' => [
				'-prefilters' => [
					ContentType::class,
				],
			],
			'getAvailableDefinitions' => [
				'-prefilters' => [
					ContentType::class,
				],
			],
			'getCrmContext' => [
				'-prefilters' => [
					ContentType::class,
				],
			],
			'getStorageData' => [
				'-prefilters' => [
					ContentType::class,
				],
			],
		];
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new ContentType([ContentType::JSON]),
			new CloseSession(),
			new McpProxyAuthorization(),
		];
	}

	public function getAgentMemoryAction(AuthenticatedUserDto $authenticatedUser, AgentMemoryProvider $agentMemoryProvider, string $id): array
	{
		return $agentMemoryProvider->getData($authenticatedUser->id, $id, $agentMemoryProvider->getSupportedKeys());
	}

	public function setAgentMemoryAction(AuthenticatedUserDto $authenticatedUser, AgentMemoryProvider $agentMemoryProvider, string $id, array $memoryItems): bool
	{
		$memory = new ContextDataDto(
			$id,
			'MEMORY_ITEMS',
			$memoryItems,
		);

		return $agentMemoryProvider->saveData($authenticatedUser->id, $memory);

	}

	public function getAgentPlanAction(AuthenticatedUserDto $authenticatedUser, AgentPlanProvider $agentPlanProvider, string $planId): array
	{
		return $agentPlanProvider->getData($authenticatedUser->id, $planId, $agentPlanProvider->getSupportedKeys());
	}

	public function setAgentPlanAction(AuthenticatedUserDto $authenticatedUser, AgentPlanProvider $agentPlanProvider, string $planId, array $plannedItems, bool $planFinished = false): bool
	{
		$plan = new ContextDataDto(
			$planId,
			'PLANNED_ITEMS',
			$plannedItems,
		);
		$planSaved = $agentPlanProvider->saveData($authenticatedUser->id, $plan);

		if ($planFinished)
		{
			$finished = new ContextDataDto(
				$planId,
				'PLAN_FINISHED',
				[true],
			);

			$finishedSaved = $agentPlanProvider->saveData($authenticatedUser->id, $finished);
		}

		return $planSaved && ($finishedSaved ?? true);
	}

	public function setAgentBusinessTypeAction(AuthenticatedUserDto $authenticatedUser, AgentPlanProvider $agentPlanProvider, string $planId, string $businessType): bool
	{
		$businessTypeDto = new ContextDataDto(
			$planId,
			'BUSINESS_TYPE',
			[$businessType],
		);

		return $agentPlanProvider->saveData($authenticatedUser->id, $businessTypeDto);
	}

	public function getAvailableDefinitionsAction(AuthenticatedUserDto $authenticatedUser, string $aiEngine = null, array $markers = []): array
	{
		$userId = $authenticatedUser->id;
		$definitionProvider = ServiceLocator::getInstance()->get(DefinitionProvider::class);

		$context = new \Bitrix\AI\Context('aiassistant', 'aiassistant');

		$engine = match ($aiEngine)
		{
			'yandex' => new YandexGPT($context),
			'giga' => new GigaChat($context),
			default => new ChatGPT($context),
		};

		$definitionProvider->setPromptSetup(
			new PromptSetupDto(
				$engine,
				$markers,
			),
		);

		$agents = $definitionProvider->getAgents($userId);
		$scenarios = $definitionProvider->getScenarios($userId);

		return [
			'agents' => $agents,
			'scenarios' => $scenarios,
		];
	}

	public function getStorageDataAction(
		AuthenticatedUserDto $authenticatedUser,
		ProfileManager $profileManager,
		string $entityType,
		string $entityId,
		array $keys = [],
	): ?array
	{
		if (!$profileManager->hasStorageProviders($entityType))
		{
			$this->addError(new Error('Unknown storage entity type'));
			return null;
		}

		try
		{
			return $profileManager->getStorageData($authenticatedUser->id, $entityType, $entityId, $keys);
		}
		catch (LogicException $exception)
		{
			$this->addError(new Error($exception->getMessage()));

			return null;
		}
	}

	public function setStorageDataAction(
		AuthenticatedUserDto $authenticatedUser,
		ProfileManager $profileManager,
		string $entityType,
		string $entityId,
		string $key,
		array $value,
	): ?bool
	{
		if (!$profileManager->hasStorageProviders($entityType))
		{
			$this->addError(new Error('Unknown storage entity type'));
			return null;
		}

		$dto = new ContextDataDto($entityId, $key, $value);

		try
		{
			return $profileManager->storeStorageData($authenticatedUser->id, $entityType, $dto);
		}
		catch (LogicException $exception)
		{
			$this->addError(new Error($exception->getMessage()));

			return null;
		}
	}

	public function getCrmContextAction(AuthenticatedUserDto $authenticatedUser, ContextProvider $contextProvider): array
	{
		Loader::requireModule('crm');

		$contextProvider->addEntity(new ContextEntityDescriptorDto('CRM', '',
			[
				'DEAL',
				'LEAD',
			],
		));

		$contextProvider->setUserKeys(['ID', 'NAME', 'LAST_NAME']);
		$contextProvider->setUserProfileKeys(['USER_CAN_USE_SUPPORT']);

		return $contextProvider->getContextForRequest(new MessageContextDto($authenticatedUser->id, 0));
	}
}
