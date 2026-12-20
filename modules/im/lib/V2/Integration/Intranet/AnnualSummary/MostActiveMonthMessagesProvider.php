<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\AnnualSummary;

use Bitrix\Main\Type\Date;

/**
 * Messages the user sent in the most active month of the period, or 0 without messages.
 *
 * The month itself is the metric of MostActiveMonthProvider.
 */
class MostActiveMonthMessagesProvider extends AbstractSummaryProvider
{
	public const PROVIDER_ID = 'im.most_active_month_messages';

	/**
	 * Equal to MessageProvider::USER_ID_LIMIT on purpose: a step reads the same rows of the same users
	 * as the sent-messages step, so the worst steps of both are compared directly.
	 */
	public const USER_ID_LIMIT = 50;

	public function __construct(
		Date $from,
		Date $to,
		private readonly ActiveMonthCalculator $calculator,
	)
	{
		parent::__construct($from, $to);
	}

	public function getId(): string
	{
		return self::PROVIDER_ID;
	}

	public function getUserIdLimit(): int
	{
		return self::USER_ID_LIMIT;
	}

	protected function calculate(int $userId): int
	{
		return $this->calculator->calculate($userId, $this->from, $this->to)->messages;
	}
}
