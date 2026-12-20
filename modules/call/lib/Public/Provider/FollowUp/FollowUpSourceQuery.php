<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Provider\FollowUp;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Type\DateTime;

/**
 * What a source lists a page of follow-ups by ({@see FollowUpSource::list()}).
 *
 * A position of the order is `{startDate, id}`: the start of a follow-up in {@see DATE_FORMAT} and its local id in
 * the source; positions compare by the start and then by the id. The id of `after` may be zero or negative: that is
 * how call names the position of one of its calls, which stands before every follow-up of the source of that start.
 */
final class FollowUpSourceQuery
{
	/** The form of the start in a position: the cursor of call.followup.list, microseconds included. */
	public const DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

	public const DIRECTION_ASC = 'asc';
	public const DIRECTION_DESC = 'desc';

	/**
	 * @param bool $administrator the viewer is an administrator of the portal
	 * @param int $participantId whose follow-ups are listed: 0 - everybody's, for an administrator only. Resolved by
	 *     the rule of call: a viewer who is not an administrator always lists their own
	 * @param int|null $chatId only the follow-ups of this chat
	 * @param string $direction {@see DIRECTION_ASC} or {@see DIRECTION_DESC}, by the start and then by the id
	 * @param int $limit at most this many follow-ups
	 * @param array{startDate: string, id: int}|null $after the page starts right behind this position; null - from the
	 *     start of the period in the direction
	 * @param list<string>|null $select paths of the `select` of call.followup; null - the six fields by default
	 * @param string $mentionFormat `bb`, `html` or `none`, as in call.followup
	 * @throws ArgumentException for an unknown direction, a limit below 1 or `after` that is not a position
	 */
	public function __construct(
		public readonly int $viewerId,
		public readonly bool $administrator,
		public readonly int $participantId,
		public readonly DateTime $from,
		public readonly DateTime $to,
		public readonly ?int $chatId,
		public readonly string $direction,
		public readonly int $limit,
		public readonly ?array $after,
		public readonly ?array $select,
		public readonly string $mentionFormat,
	)
	{
		if (!in_array($direction, [self::DIRECTION_ASC, self::DIRECTION_DESC], true))
		{
			throw new ArgumentOutOfRangeException('direction', [self::DIRECTION_ASC, self::DIRECTION_DESC]);
		}
		if ($limit < 1)
		{
			throw new ArgumentOutOfRangeException('limit', 1);
		}
		if ($after !== null && !self::isPosition($after))
		{
			throw new ArgumentException('A position is {startDate, id}, the start in ' . self::DATE_FORMAT, 'after');
		}
	}

	/**
	 * Whether $value is a position of the order: exactly `{startDate, id}`, the start in {@see DATE_FORMAT}.
	 */
	public static function isPosition(mixed $value): bool
	{
		if (
			!is_array($value)
			|| count($value) !== 2
			|| !is_string($value['startDate'] ?? null)
			|| !is_int($value['id'] ?? null)
		)
		{
			return false;
		}

		$start = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $value['startDate']);
		$errors = \DateTimeImmutable::getLastErrors() ?: ['warning_count' => 0, 'error_count' => 0];

		return $start !== false && $errors['warning_count'] === 0 && $errors['error_count'] === 0;
	}
}
