<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Command\Marketing;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDismissMode;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\AbstractBannerCodeHandler;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\DismissBannerHandler;

/**
 * Keeps the refusal of a banner dismissed for the day until the next day of the portal. A banner dismissed
 * for good is turned away with nothing written: its refusal is a code of the list of dismissed elements,
 * which the client writes through mobile.v2.Dismiss.dismiss.
 */
final class DismissBannerCommand extends AbstractBannerCommand
{
	public const ERROR_DISMISS_MODE_MISMATCH = 'MARKETING_DISMISS_MODE_MISMATCH';

	private readonly DismissBannerHandler $handler;

	public function __construct(int $userId, string $code, ?DismissBannerHandler $handler = null)
	{
		parent::__construct($userId, $code);

		$this->handler = $handler ?? new DismissBannerHandler();
	}

	protected function getHandler(): AbstractBannerCodeHandler
	{
		return $this->handler;
	}

	protected function refuse(BannerDefinition $banner): ?Error
	{
		if ($banner->dismissMode === BannerDismissMode::Day)
		{
			return null;
		}

		return new Error(
			'The banner is dismissed through the list of dismissed elements.',
			self::ERROR_DISMISS_MODE_MISMATCH,
			['dismissCode' => $banner->getDismissCode()],
		);
	}

	protected function execute(): Result
	{
		return ($this->handler)($this);
	}
}
