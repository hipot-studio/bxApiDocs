<?php

declare(strict_types=1);

namespace Bitrix\Landing\Integration\AiAssistant\Service;

use Bitrix\AiAssistant\Integrations\Rest\SignedChatContextReader;
use Bitrix\AiAssistant\Trigger\Model\TriggerTable;
use Bitrix\AiAssistant\Trigger\Repository\ChatMapRepository;
use Bitrix\Landing\Copilot\Generation;
use Bitrix\Landing\Copilot\Manager;
use Bitrix\Landing\Integration\AiAssistant\AiSiteChangeGenerationHelper;
use Bitrix\Landing\Integration\AiAssistant\Contract\AiSiteChatBindingContract;
use Bitrix\Main\Security\Sign\Signer;

class AiSiteEditOrigin
{
	public const URL_PARAM = 'ai_agent_edit';
	public const CREATED_EDITOR_URL_PARAM = 'ai_created_edit';
	private const SIGNING_SALT = 'landing.ai-site.editor';
	private const DATA_CHAT_ENTITY_ID_KEY = 'aiSiteEditChatEntityId';

	public function assertCompatible(): void
	{
		if (!$this->supportsSignedChatContext() && $this->usesPersonalQuota())
		{
			throw new \RuntimeException(
				'AI_SITE_CHAT_CONTEXT_UNAVAILABLE: Update the aiassistant module'
				. ' before editing sites with personal AI limits.',
			);
		}
	}

	protected function supportsSignedChatContext(): bool
	{
		return class_exists(SignedChatContextReader::class)
			&& method_exists(ChatMapRepository::class, 'findEntityIdByChat')
		;
	}

	protected function usesPersonalQuota(): bool
	{
		return Manager::usesPersonalQuota();
	}

	public static function sign(int $userId, int $siteId): string
	{
		return hash('sha256', (new Signer())->getSignature($userId . ':' . $siteId, self::SIGNING_SALT));
	}

	public static function getAgentChatEntityId(int $bindingId, int $userId, int $siteId): string
	{
		return $bindingId . ':agent:' . substr(self::sign($userId, $siteId), 0, 32);
	}

	public static function signCreatedEditor(int $userId, int $siteId, int $bindingId): string
	{
		return hash('sha256', (new Signer())->getSignature(
			$userId . ':' . $siteId . ':' . $bindingId,
			'landing.ai-site.created-editor',
		));
	}

	public function captureGenerationContext(
		Generation $generation,
		int $userId,
		int $pageId,
		int $expectedBindingId = 0,
	): void
	{
		$origin = $this->findChatBinding($userId, $pageId, $expectedBindingId);
		if ($origin === null)
		{
			return;
		}

		$generation->setData(self::DATA_CHAT_ENTITY_ID_KEY, $origin['entityId']);
		if ($origin['fromAgent'])
		{
			$generation->markFromAgentHandoff();
		}
	}

	public static function getGenerationChatEntityId(Generation $generation): ?string
	{
		$entityId = $generation->getData(self::DATA_CHAT_ENTITY_ID_KEY);

		return is_string($entityId) && $entityId !== '' ? $entityId : null;
	}

	/** @return array{entityId: string, fromAgent: bool}|null */
	private function findChatBinding(int $userId, int $pageId, int $expectedBindingId): ?array
	{
		$this->assertCompatible();
		if ($userId <= 0 || $pageId <= 0 || !$this->supportsSignedChatContext())
		{
			return null;
		}

		$context = (new SignedChatContextReader())->read();
		if ($context === null || $context->userId !== $userId)
		{
			return null;
		}

		$siteId = AiSiteChangeGenerationHelper::resolveSiteIdByPageId($pageId);
		if ($siteId <= 0)
		{
			return null;
		}

		$trigger = TriggerTable::getRow([
			'select' => ['ID'],
			'filter' => ['=CODE' => AiSiteChatBindingContract::TRIGGER_CODE],
		]);
		if ($trigger === null)
		{
			return null;
		}

		$entityId = (new ChatMapRepository())->findEntityIdByChat($userId, (int)$trigger['ID'], $context->chatId);
		if ($entityId === null)
		{
			return null;
		}

		$bindings = new AiSiteBindingService();
		$bindingId = (int)($bindings->parseChatEntityId($entityId)['bindingId'] ?? 0);
		if ($bindingId <= 0 || ($expectedBindingId > 0 && $expectedBindingId !== $bindingId))
		{
			return null;
		}

		$binding = $bindings->getByIdForUser($bindingId, $userId);
		if (($binding['SITE_ID'] ?? null) !== $siteId)
		{
			return null;
		}

		return [
			'entityId' => $entityId,
			'fromAgent' => hash_equals(self::getAgentChatEntityId($bindingId, $userId, $siteId), $entityId)
				|| (($binding['FROM_AGENT_HANDOFF'] ?? false)
					&& in_array($entityId, [
						$bindings->getChatEntityId($bindingId, false),
						$bindings->getChatEntityId($bindingId, true),
					], true)),
		];
	}
}
