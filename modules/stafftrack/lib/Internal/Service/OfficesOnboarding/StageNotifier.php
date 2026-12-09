<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeNotificationGateway;
use Bitrix\StaffTrack\Internal\Integration\Im\PortalNotificationSender;

class StageNotifier
{
	private const PAGE_PATH = 'stafftrack/offices/';
	private const SUB_TAG_PREFIX = 'STAFFTRACK|OFFICES_ONBOARDING';
	private const STAGE_ONE_CODE = 'N01';
	private const LINE_BREAK = '[br]';
	private const PLAIN_LINE_BREAK = "\n";

	private PortalNotificationSender $sender;

	public function __construct(?PortalNotificationSender $sender = null)
	{
		$this->sender = $sender ?? new OfficeNotificationGateway();
	}

	/**
	 * @param int[] $userIds
	 */
	public function notifyStageOne(array $userIds): void
	{
		$this->notify($userIds, self::STAGE_ONE_CODE, [
			'STAFFTRACK_OFFICES_ONBOARDING_NOTIFY_STAGE1_TITLE',
			'STAFFTRACK_OFFICES_ONBOARDING_NOTIFY_STAGE1_TEXT',
		]);
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}

	protected function logFailure(\Throwable $exception, int $recipientId): void
	{
		AddMessage2Log(
			'StageNotifier: the onboarding notification for user ' . $recipientId
				. ' failed: ' . $exception->getMessage(),
			'stafftrack',
		);
	}

	/**
	 * @param int[] $userIds
	 * @param string[] $lineKeys
	 */
	private function notify(array $userIds, string $code, array $lineKeys): void
	{
		$link = $this->getSiteDir() . self::PAGE_PATH;
		$message = static fn (?string $languageId = null): string
			=> self::render($lineKeys, self::LINE_BREAK, $languageId, $link);
		$plainMessage = static fn (?string $languageId = null): string
			=> self::render($lineKeys, self::PLAIN_LINE_BREAK, $languageId) . self::PLAIN_LINE_BREAK . $link;

		foreach ($userIds as $userId)
		{
			$recipientId = (int)$userId;
			if ($recipientId <= 0)
			{
				continue;
			}

			try
			{
				$this->sender->sendToUser(
					$recipientId,
					implode('|', [self::SUB_TAG_PREFIX, $code, $recipientId]),
					$message,
					$plainMessage,
					$link,
				);
			}
			catch (\Throwable $exception)
			{
				$this->logFailure($exception, $recipientId);
			}
		}
	}

	/**
	 * @param string[] $lineKeys
	 */
	private static function render(array $lineKeys, string $lineBreak, ?string $languageId, ?string $link = null): string
	{
		$lines = array_map(
			static fn (string $key): string => (string)Loc::getMessage($key, null, $languageId),
			$lineKeys,
		);
		if ($link !== null)
		{
			$lastIndex = array_key_last($lines);
			$lines[$lastIndex] = '[url=' . $link . ']' . $lines[$lastIndex] . '[/url]';
		}

		return implode($lineBreak, $lines);
	}
}
