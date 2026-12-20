<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AiAssistant;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Service\Bot\BotManager;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Promotion\Internals\PortalAge;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class AiAssistantService
{
	private const BITRIX_GPT_AGENT_PROMO_CUTOFF_DATE_OPTION = 'launch_banner_cutoff_date';

	private ?BotManager $botManager = null;

	public function __construct()
	{
		if (Loader::includeModule('aiassistant') && Loader::includeModule('imbot'))
		{
			$this->botManager = ServiceLocator::getInstance()->get(BotManager::class);
		}
	}

	public function isAiAssistantAvailable(): bool
	{
		return $this->botManager?->isAvailable() ?? false;
	}

	public function getBotId(): int
	{
		return $this->botManager?->getBotId() ?? 0;
	}

	public function getPersonalAiAssistantChatId(int $userId): int
	{
		// TODO: add cache!!!
		$botId = $this->getBotId();
		if ($botId === 0)
		{
			return 0;
		}

		return \CIMMessage::GetChatId($botId, $userId, false);
	}

	public function isAiAssistantChat(Chat $chat): bool
	{
		if ($this->getBotId() === 0)
		{
			return false;
		}

		if (!($chat instanceof Chat\PrivateChat))
		{
			return false;
		}

		return $chat->getRelationByUserId($this->getBotId()) !== null;
	}

	public function isBitrixGptV2Available(string $option): bool
	{
		if (!Loader::includeModule('aiassistant'))
		{
			return false;
		}

		return Feature::getInstance()->isBitrixGptV2Available($option, 'im');
	}

	/**
	 * Research mode of the one-on-one BitrixGPT chat is a feature flag of the assistant module, asked
	 * through its facade: an older module without the method keeps Research off, while a flag class
	 * removed later reads as enabled and needs no change here.
	 */
	public function isBitrixGptResearchAvailable(): bool
	{
		if (
			!Loader::includeModule('aiassistant')
			|| !method_exists(Feature::class, 'isBitrixGptResearchAvailable')
		)
		{
			return false;
		}

		return Feature::getInstance()->isBitrixGptResearchAvailable();
	}

	/**
	 * The scenario library is gated by the assistant module, and the key lives there: the messenger
	 * only delivers the answer to its clients. Hence a named method instead of a key of our own
	 * passed to the generic gate above.
	 */
	public function isAiRequestTemplatesAvailable(): bool
	{
		// The method appeared in aiassistant 26.1900.0; the update of im does not depend on it,
		// so an older assistant module keeps the library switched off instead of a fatal error.
		if (
			!Loader::includeModule('aiassistant')
			|| !method_exists(Feature::class, 'isAiRequestTemplatesAvailable')
		)
		{
			return false;
		}

		return Feature::getInstance()->isAiRequestTemplatesAvailable();
	}

	public function isBitrixGptAgentPromoAllowedByPortalAge(): bool
	{
		return PortalAge::isCreatedBeforeCutoffDate('aiassistant', self::BITRIX_GPT_AGENT_PROMO_CUTOFF_DATE_OPTION);
	}
}
