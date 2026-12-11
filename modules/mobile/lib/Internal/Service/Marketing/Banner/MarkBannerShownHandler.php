<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Command\Marketing\AbstractBannerCommand;
use Bitrix\Mobile\Internal\Command\Marketing\MarkBannerShownCommand;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;

/**
 * Counts a showing of a banner with a limit over the period of the banner; a showing of a banner without a
 * limit is not kept. The list of dismissed elements is never written: only a refusal closes a banner.
 */
final class MarkBannerShownHandler extends AbstractBannerCodeHandler
{
	/**
	 * @return Result with array{day: string, nextDayAt: int} as data
	 */
	public function __invoke(MarkBannerShownCommand $command): Result
	{
		$result = new Result();
		$now = $this->getDay()->now();

		try
		{
			$banner = $this->findBanner($command->code)
				?? throw new SystemException('The banner is not in the catalog any more.');

			if ($banner->limit !== null)
			{
				(new BannerImpressionStorage())->record(
					$command->userId,
					$banner->code,
					BannerImpressionStorage::periodKeyOf($banner),
					$banner->limit,
					$command->impressionId,
					$this->getCatalogKeys($now),
				);
			}
		}
		catch (\Exception $exception)
		{
			$this->getLog()->write(
				'Marketing banners: the showing of "' . $command->code . '" is not counted - '
				. SelectionLog::describe($exception),
			);

			return $result->addError(
				new Error('Could not count the showing.', AbstractBannerCommand::ERROR_WRITE_FAILED),
			);
		}

		return $result->setData($this->getDay()->info($now));
	}

	/**
	 * The current periods of the banners of the catalog, null for a period that ended before the day of the
	 * portal started. A period ending today keeps its count until the day is over, which holds a count longer
	 * and never drops one too early. A banner without a limit keeps its count too: a new limit goes on from it.
	 *
	 * @return array<string, ?string> code => the key of its period
	 */
	private function getCatalogKeys(DateTime $now): array
	{
		$dayStart = $this->getDay()->date($now)->format(BannerDefinition::MOMENT_FORMAT);
		$keys = [];
		foreach ($this->getCatalog()->getBanners() as $banner)
		{
			$keys[$banner->code] = $banner->to === null || $dayStart < $banner->to
				? BannerImpressionStorage::periodKeyOf($banner)
				: null;
		}

		return $keys;
	}
}
