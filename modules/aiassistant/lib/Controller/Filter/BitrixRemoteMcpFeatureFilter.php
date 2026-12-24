<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpLockDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\LockReason;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\Service\McpTokenRevokeService;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);
// Two of the four reasons are already worded for the neighbouring filter of the same domain, so
// the phrase is reused instead of copied: one wording, one translation, no drift between them.
// The keys are taken from that filter rather than repeated here, so its rename reaches this map.
Loc::loadMessages(__DIR__ . '/RemoteMcpSubscriptionFilter.php');
// A region without the feature is refused by the plain "not available" of the token connection:
// it names neither a tariff nor the administrator.
Loc::loadMessages(dirname(__DIR__, 2) . '/Service/McpTokenRevokeService.php');

class BitrixRemoteMcpFeatureFilter extends Base
{
	private const HTTP_CODE_NOT_FOUND = 404;

	private const MESSAGE_KEYS = [
		LockReason::Disabled->value => 'AIASSISTANT_REMOTE_MCP_TURNED_OFF_BY_ADMIN',
		LockReason::Tariff->value => RemoteMcpSubscriptionFilter::PAID_SUBSCRIPTION_MESSAGE_KEY,
		LockReason::NoSubscription->value => RemoteMcpSubscriptionFilter::MARKETPLACE_SUBSCRIPTION_MESSAGE_KEY,
		LockReason::TariffVibe->value => 'AIASSISTANT_REMOTE_MCP_VIBE_PLUS_REQUIRED',
	];

	public function onBeforeAction(Event $event): ?EventResult
	{
		$lock = RemoteMcpFeature::getInstance()->resolveLock();

		if ($lock === null)
		{
			return null;
		}

		$this->addError(new Error(
			$lock->isFeatureMissingInRegion
				? $this->getRegionRefusalMessage()
				: $this->getRefusalMessage($lock->reason),
			self::HTTP_CODE_NOT_FOUND,
			$this->buildCustomData($lock),
		));

		return new EventResult(EventResult::ERROR, null, null, $this);
	}

	private function getRefusalMessage(LockReason $reason): string
	{
		$fallbackKey = self::MESSAGE_KEYS[LockReason::Disabled->value];

		// A reason without a phrase of its own falls back to the wording of the switched off
		// feature; a missing phrase is reported by its key rather than as an empty refusal.
		return $this->getPhrase(self::MESSAGE_KEYS[$reason->value] ?? $fallbackKey)
			?? $this->getPhrase($fallbackKey)
			?? $fallbackKey
		;
	}

	private function getRegionRefusalMessage(): string
	{
		return $this->getPhrase(McpTokenRevokeService::CONNECTION_NOT_AVAILABLE_MESSAGE)
			?? $this->getRefusalMessage(LockReason::Disabled)
		;
	}

	private function getPhrase(string $key): ?string
	{
		$message = (string)Loc::getMessage($key);

		return $message === '' ? null : $message;
	}

	/**
	 * Reason and the way out of it. The names stay clear of the error taxonomy of the connection
	 * pre-check, which the wizard reads from `category` and `code` of the same field.
	 *
	 * A field of a way out that does not exist is not sent at all: an absent slider is what tells
	 * the client there is nothing to open, and a region without the feature offers nothing.
	 *
	 * @return array<string, string>
	 */
	private function buildCustomData(McpLockDto $lock): array
	{
		$customData = ['lockReason' => $lock->reason->value];

		if ($lock->sliderCode !== null)
		{
			$customData['sliderCode'] = $lock->sliderCode;
		}

		if ($lock->sliderFeatureId !== null)
		{
			$customData['sliderFeatureId'] = $lock->sliderFeatureId;
		}

		return $customData;
	}
}
