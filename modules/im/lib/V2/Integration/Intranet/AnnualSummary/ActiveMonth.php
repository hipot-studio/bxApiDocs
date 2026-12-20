<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\AnnualSummary;

/**
 * The month of the period with the most messages of the user, the number of messages in it
 * and the number of all messages the user sent within the range of identifiers of the period.
 *
 * A zero month means the period holds no message of the user; the number is zero then as well.
 * The sent messages are not tied to the month: messages with a date outside of the period still count.
 */
final readonly class ActiveMonth
{
	public function __construct(
		public int $month,
		public int $messages,
		public int $sentMessages,
	)
	{
	}
}
