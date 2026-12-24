<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Carrier of the suggested chat title for the image announcement: the chat is created with the bot
 * message turned off, so the inherited empty getMessage() is the whole message contract here.
 */
final class ImageLaunchBannerAction extends BaseAction
{
	private const SUGGESTED_TITLE = 'AIASSISTANT_IMAGE_LAUNCH_BANNER_CHAT_TITLE';

	public static function getCode(): string
	{
		return 'aiassistant.image-launch-banner';
	}

	public function getSuggestedTitle(?string $entityId = null): ?string
	{
		return Loc::getMessage(self::SUGGESTED_TITLE);
	}

	public function isDirectExecutionAllowed(): bool
	{
		return false;
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		return false;
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		return false;
	}

	protected function needCompleteAfterRun(): bool
	{
		return false;
	}
}
