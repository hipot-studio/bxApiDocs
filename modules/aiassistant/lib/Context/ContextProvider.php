<?php

namespace Bitrix\AiAssistant\Context;

use Bitrix\AiAssistant\Context\Dto\ContextEntityDescriptorDto;
use Bitrix\AiAssistant\Context\Dto\MessageContextDto;
use Bitrix\AiAssistant\Context\Exception\McpContextBuildException;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Service\McpServerBuilder;
use Bitrix\AiAssistant\DataProviders\History\SimpleContextBuilder;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\Main\Engine\UrlManager;

class ContextProvider
{
	private array $userKeys = [];
	private array $userProfileKeys = [];
	private array $portalKeys = [];

	/** @var ContextEntityDescriptorDto[] $additionalEntities */
	private array $additionalEntities = [];

	public function __construct(
		protected ProfileManager $profileManager,
		protected McpServerBuilder $mcpServerBuilder,
		protected ?SimpleContextBuilder $simpleContextBuilder = null,
	)
	{
	}

	public function getContextForRequest(MessageContextDto $messageContextDto): array
	{
		$mcpServers = [];
		if ($messageContextDto->mcpAuthIds !== [])
		{
			$mcpServers = $this->mcpServerBuilder->buildExternalServerList(
				$messageContextDto->userId,
				$messageContextDto->mcpAuthIds,
			);

			if (
				!array_is_list($mcpServers)
				|| count($mcpServers) !== count($messageContextDto->mcpAuthIds)
			)
			{
				throw new McpContextBuildException('MCP server context could not be built completely');
			}
		}

		$context = [
			'user' => $this->getUserContext($messageContextDto->userId),
			'portal' => $this->getPortalContext($messageContextDto->userId),
			'user_profile' => $this->getUserProfileContext($messageContextDto->userId),
			'chat_history' => $this->getChatHistory(
				$messageContextDto->userId,
				$messageContextDto->chatId,
				$messageContextDto->beforeMessageId,
				$messageContextDto->senderBotId
			),
			'mcp' => $mcpServers,
		];

		foreach ($this->additionalEntities as $entity)
		{
			$data = $this->profileManager->getData($messageContextDto->userId, $entity);
			if (!empty($data))
			{
				// Funnel, stage and custom field names are typed by a user and never pass the decoder,
				// so a [USER=…] literal there would name a person the agent prompt treats as confirmed.
				$context[$entity->type] = IdPreservingDecoder::defuseResidualTagsDeep($data);
			}
		}

		return $context;
	}

	public function getSimpleContextForRequest(
		MessageContextDto $messageContextDto,
		array $legacyHistory,
	): ?array
	{
		if (
			!Feature::getInstance()->isSimpleContextAvailable()
			|| $messageContextDto->beforeMessageId === null
		)
		{
			return null;
		}

		$builder = $this->simpleContextBuilder ??= new SimpleContextBuilder();

		return $builder->build(
			userId: $messageContextDto->userId,
			chatId: $messageContextDto->chatId,
			triggerMessageId: $messageContextDto->beforeMessageId,
			senderBotId: $messageContextDto->senderBotId,
			legacyHistory: $legacyHistory,
		);
	}

	private function getUserContext(int $userId): array
	{
		return empty($this->userKeys)
			? []
			: $this->getUserData($userId);
	}

	private function getPortalContext(int $userId): array
	{
		return empty($this->portalKeys)
			? []
			: $this->getPortalData($userId);
	}

	private function getUserProfileContext(int $userId): array
	{
		return empty($this->userProfileKeys)
			? []
			: $this->getProfileDataForUser($userId);
	}

	private function getUserData(int $userId): array
	{
		return $this->profileManager->getData(
			$userId,
			$this->getContextEntityDescriptorDto('USER', $userId, $this->userKeys)
		);
	}

	private function getPortalData(int $userId): array
	{
		return $this->profileManager->getData(
			$userId,
			$this->getContextEntityDescriptorDto(
				'PORTAL',
				$this->getHostUrl(),
				$this->portalKeys
			)
		);
	}

	private function  getChatHistory(int $userId, int $chatId, ?int $beforeMessageId = null, ?int $senderBotId = null): array
	{
		$keys = [];
		if ($beforeMessageId !== null)
		{
			$keys['beforeMessageId'] = $beforeMessageId;
			$keys['senderBotId'] = $senderBotId;
		}

		return $this->profileManager->getData(
			$userId,
			$this->getContextEntityDescriptorDto('CHAT_HISTORY', (string)$chatId, $keys)
		);
	}

	private function getProfileDataForUser(int $userId): array
	{
		return $this->profileManager->getData(
			$userId,
			$this->getContextEntityDescriptorDto('USER_PROFILE', $userId, $this->userProfileKeys)
		);
	}

	public function setUserKeys(array $userKeys): self
	{
		$this->userKeys = $userKeys;

		return $this;
	}

	public function setUserProfileKeys(array $userProfileKeys): self
	{
		$this->userProfileKeys = $userProfileKeys;

		return $this;
	}

	public function setPortalKeys(array $portalKeys): self
	{
		$this->portalKeys = $portalKeys;

		return $this;
	}

	public function addEntity(ContextEntityDescriptorDto $entity): self
	{
		$this->additionalEntities[] = $entity;

		return $this;
	}

	private function getContextEntityDescriptorDto(
		string $entityType,
		string $entityId,
		array  $entityKeys = [],
	): ContextEntityDescriptorDto
	{
		return new ContextEntityDescriptorDto($entityType, $entityId, $entityKeys);
	}

	/**
	 * @return string
	 */
	protected function getHostUrl(): string
	{
		return UrlManager::getInstance()->getHostUrl();
	}
}
