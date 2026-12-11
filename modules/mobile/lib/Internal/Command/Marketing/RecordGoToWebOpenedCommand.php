<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Command\Marketing;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\RecordGoToWebOpenedHandler;
use Bitrix\Mobile\Public\Features\BannerSlotFeature;

/**
 * Records that the user opened the screen "log in from a computer". While the placement banners are
 * switched off nothing is recorded and the answer says so.
 */
final class RecordGoToWebOpenedCommand extends AbstractCommand
{
	private readonly RecordGoToWebOpenedHandler $handler;

	public function __construct(
		public readonly int $userId,
		?RecordGoToWebOpenedHandler $handler = null,
	)
	{
		$this->handler = $handler ?? new RecordGoToWebOpenedHandler();
	}

	protected function beforeRun(): ?Result
	{
		if (Feature::isDisabled(BannerSlotFeature::class))
		{
			return (new Result())->setData(['recorded' => false]);
		}

		if ($this->userId <= 0)
		{
			return (new Result())->addError(
				new Error('The user is unknown.', AbstractBannerCommand::ERROR_INVALID_USER),
			);
		}

		return null;
	}

	protected function execute(): Result
	{
		return ($this->handler)($this);
	}
}
