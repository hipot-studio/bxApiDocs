<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\AnnualSummary;

use Bitrix\Main\Type\Date;

/**
 * The three message metrics of the user from one query: messages sent within the range of identifiers
 * of the period, the month of the period with the most messages and the number of messages in it.
 * Without messages each row is 0.
 *
 * The rows carry codes other than the id of the provider: AnnualSummaryRepository takes the code
 * of a row from the row itself, not from the provider that gave it.
 */
class MostActiveMonthProvider extends AbstractSummaryProvider
{
	public const PROVIDER_ID = 'im.most_active_month';

	/**
	 * Literals, not the ids of MessageProvider and MostActiveMonthMessagesProvider:
	 * those classes stay only until the walks started before the update are over.
	 */
	public const SENT_MESSAGES_CODE = 'im.sent_messages';
	public const MONTH_MESSAGES_CODE = 'im.most_active_month_messages';

	/**
	 * Equal to MessageProvider::USER_ID_LIMIT on purpose: the same WHERE now also yields im.sent_messages,
	 * so a step is compared directly with the former sent-messages step and keeps its step budget.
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

	/**
	 * @return array<string, int>
	 */
	protected function calculateMetrics(int $userId): array
	{
		$activeMonth = $this->calculator->calculate($userId, $this->from, $this->to);

		return [
			self::SENT_MESSAGES_CODE => $activeMonth->sentMessages,
			self::PROVIDER_ID => $activeMonth->month,
			self::MONTH_MESSAGES_CODE => $activeMonth->messages,
		];
	}

	protected function calculate(int $userId): int
	{
		return $this->calculateMetrics($userId)[self::PROVIDER_ID];
	}
}
