<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Mobile\Internal\Command\Marketing\AbstractBannerCommand;
use Bitrix\Mobile\Internal\Command\Marketing\DismissBannerCommand;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDismissMode;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;

/**
 * Keeps the refusal of a banner dismissed for the day: its dismissal code is closed until the next day of
 * the portal. A banner dismissed for good never comes here: its refusal is the same code closed for good,
 * which the client writes itself, and the command turns it away before the handler runs.
 */
final class DismissBannerHandler extends AbstractBannerCodeHandler
{
	/**
	 * @return Result with array{day: string, nextDayAt: int, dismiss: string} as data
	 */
	public function __invoke(DismissBannerCommand $command): Result
	{
		$result = new Result();
		$now = $this->getDay()->now();

		try
		{
			$banner = $this->findBanner($command->code)
				?? throw new SystemException('The banner is not in the catalog any more.');
			$this->closeUntilNextDay($command->userId, $banner, $now);
		}
		catch (\Exception $exception)
		{
			$this->getLog()->write(
				'Marketing banners: the refusal of "' . $command->code . '" is not kept - '
				. SelectionLog::describe($exception),
			);

			return $result->addError(
				new Error('Could not keep the refusal.', AbstractBannerCommand::ERROR_WRITE_FAILED),
			);
		}

		return $result->setData($this->getDay()->info($now) + ['dismiss' => BannerDismissMode::Day->value]);
	}
}
