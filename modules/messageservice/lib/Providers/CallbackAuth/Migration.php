<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\UpdateSystem\Migration as UpdateMigration;
use Bitrix\MessageService\Providers\Base\Option;
use Bitrix\MessageService\MessageType;

/**
 * Prepares the callback authentication transition: records the migration moment and the end of the
 * legacy window once and creates the sender tokens for every sender that already has options.
 */
final class Migration
{
	private const SENDER_IDS = [
		'twilio',
		'smsru',
		'smslineby',
		'ismscenter',
		'smsastby',
		'ednaru',
		'smsednaru',
		'ednaruimhpx',
	];

	private const MODULE_ID = 'messageservice';

	private static ?self $instance = null;

	public static function getInstance(): self
	{
		return self::$instance ??= new self();
	}

	public function prepare(): void
	{
		$this->recordWindow();

		foreach (self::SENDER_IDS as $senderId)
		{
			try
			{
				$optionManager = new Option(MessageType::SMS, $senderId);
				if ($optionManager->getOptions() === [])
				{
					continue;
				}

				(new TokenManager($senderId, $optionManager))->ensure();
			}
			catch (\Throwable $exception)
			{
				// One broken sender must not stop the preparation of the others.
				continue;
			}
		}
	}

	private function recordWindow(): void
	{
		if ((new LegacyWindow())->isRecorded())
		{
			return;
		}

		$migrationTime = time();
		$options = UpdateMigration::getInstance()->option();
		$options->set(self::MODULE_ID, LegacyWindow::OPTION_MIGRATION_TIME, (string)$migrationTime);
		$options->set(
			self::MODULE_ID,
			LegacyWindow::OPTION_WINDOW_END,
			(string)($migrationTime + LegacyWindow::WINDOW_SECONDS)
		);
	}
}
