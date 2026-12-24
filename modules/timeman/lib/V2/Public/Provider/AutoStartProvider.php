<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Provider;

use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\AutoStartTargetResolver;
use Bitrix\Timeman\V2\Public\Dto\AutoStart\AutoStartTarget;

/**
 * Read access to the target of the auto start of the user's work day: the period, its start and window, whether
 * the day is a working one and may be started from a browser, the state of the day and the auto start done in the
 * period.
 *
 * The only write it may trigger is the first use stamp of the welcome box for a user without the box state:
 * the start of the day takes the first use date from there. The holidays of the portal are read from the options of
 * the calendar without a write.
 */
final class AutoStartProvider
{
	private readonly AutoStartTargetResolver $resolver;

	public function __construct()
	{
		/** @var AutoStartTargetResolver $resolver */
		$resolver = Container::getInstance()->get(AutoStartTargetResolver::class);
		$this->resolver = $resolver;
	}

	/**
	 * @param int|null $nowUtc the moment to resolve the target at, now by default
	 */
	public function getTarget(int $userId, ?int $nowUtc = null): AutoStartTarget
	{
		$target = $this->resolver->resolve($userId, $nowUtc ?? TimeHelper::getInstance()->getUtcNowTimestamp());

		return new AutoStartTarget(
			periodKey: $target->periodKey,
			kind: $target->kind,
			dayStartAt: $target->dayStartAt,
			windowFrom: $target->windowFrom,
			windowTo: $target->windowTo,
			isWorkingDay: $target->isWorkingDay,
			isBrowserStartAllowed: $target->isBrowserStartAllowed,
			dayState: $target->dayState,
			isAutoStartedInPeriod: $target->isAutoStartedInPeriod,
			autoStartRecordId: $target->autoStartRecordId,
			autoStartedAt: $target->autoStartedAt,
		);
	}
}
