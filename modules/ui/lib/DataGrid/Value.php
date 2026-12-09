<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

/**
 * Cell values in the shapes the client renders them in. The server formats what depends
 * on the portal culture (money), the client formats what depends on the viewer (dates).
 */
final class Value
{
	private const DEADLINE_SOON_DAYS = 3;

	/**
	 * @param string|null $description a text of the item under its name, such as the description of a task
	 * @param Badge[] $badges
	 * @param TitleNote|null $note the last line, when the column gives the cell a line for it
	 * @param string|null $property a field of the item under its name, such as the type of a deal: it takes
	 *   the place of the description in a style of a value
	 */
	public static function title(
		string $text,
		?string $url = null,
		?string $description = null,
		array $badges = [],
		?TitleNote $note = null,
		?string $property = null,
	): array
	{
		$result = ['text' => $text];
		if ($url !== null)
		{
			$result['url'] = $url;
		}

		if ($property !== null && $property !== '')
		{
			$result['property'] = $property;
		}

		if ($description !== null && $description !== '')
		{
			$result['description'] = $description;
		}

		if (!empty($badges))
		{
			$result['badges'] = array_map(static fn(Badge $badge) => $badge->toArray(), array_values($badges));
		}

		if ($note !== null)
		{
			$result['note'] = $note->toArray();
		}

		return $result;
	}

	/**
	 * A percent. With a style it carries the tone of its share, which the source decides: the ring
	 * view (PercentView::Ring) paints its arc in it, a plain number takes the default tone.
	 *
	 * @return int|float|array{value: int|float, style: string}
	 */
	public static function percent(int|float $value, ?ProgressStyle $style = null): int|float|array
	{
		return $style === null ? $value : ['value' => $value, 'style' => $style->value];
	}

	/**
	 * @param list<array{text: string, currency?: bool}> $parts the text in pieces, the sign of the currency
	 * apart from the amount (MoneyFormat); their texts make the text
	 */
	public static function money(float $amount, string $currency, string $text, array $parts = []): array
	{
		$result = [
			'amount' => $amount,
			'currency' => $currency,
			'text' => $text,
		];
		if (!empty($parts))
		{
			$result['parts'] = $parts;
		}

		return $result;
	}

	/**
	 * @param string $name the name as the portal formats it; a user without one is shown by the id,
	 *   the client draws the initials of the avatar from the name
	 * @param string|null $url the profile, opened in the slider
	 * @param string|null $position the job title
	 */
	public static function user(
		int $id,
		string $name,
		?string $avatar = null,
		?string $url = null,
		?UserType $type = null,
		?string $position = null,
	): array
	{
		return array_filter(
			[
				'id' => $id,
				'name' => trim($name) !== '' ? $name : "#{$id}",
				'avatar' => $avatar,
				'url' => $url,
				'type' => $type?->value,
				'position' => $position,
			],
			static fn($value) => $value !== null && $value !== '',
		);
	}

	public static function enum(EnumOption $option): array
	{
		return $option->toArray();
	}

	/**
	 * @param int|string|null $id the id of the linked entity, for a column that narrows the page filter by it
	 * @param array{src: string, alt?: string}|null $image the picture of the entity before the text, as
	 *   Value::image() gives it
	 * @param bool $secondary a link of a list quieter than the main one, such as the company under the contact
	 *   of a client
	 */
	public static function link(
		string $text,
		string $url,
		int|string|null $id = null,
		?array $image = null,
		bool $secondary = false,
	): array
	{
		$result = [
			'text' => $text,
			'url' => $url,
		];

		if ($id !== null && $id !== '')
		{
			$result['id'] = $id;
		}

		if (!empty($image['src']))
		{
			$result['image'] = $image;
		}

		if ($secondary)
		{
			$result['secondary'] = true;
		}

		return $result;
	}

	/**
	 * A date or a date and time: both go as unix seconds.
	 */
	public static function date(?Date $date): ?int
	{
		return $date?->getTimestamp();
	}

	public static function stage(string $id): array
	{
		return ['id' => $id];
	}

	/**
	 * A due date and how close it is: a closed item is done whatever its date is, a date and time is
	 * overdue from its moment on, a plain date from the next day on. No date and no text is no value,
	 * so the cell offers its quick action.
	 *
	 * @param bool $withTime the date carries a time of day the cell shows and the editor keeps
	 * @param string|null $text the text of the chip as the list of the source writes it, a state of an item
	 *   without a date too; the cell formats the date itself without it
	 * @param LabelStyle|null $style the tinted colour of the chip as the list of the source gives it; the
	 *   cell colours the chip by the state without it
	 */
	public static function deadline(
		?Date $date,
		bool $isDone,
		bool $withTime = false,
		?string $text = null,
		?LabelStyle $style = null,
		DeadlineSize $size = DeadlineSize::Xs,
	): ?array
	{
		$hasText = $text !== null && $text !== '';
		if ($date === null && !$hasText)
		{
			return null;
		}

		$state = match (true)
		{
			$isDone => DeadlineState::Done,
			$date === null => DeadlineState::None,
			default => self::getDeadlineState($date),
		};
		$result = [
			'value' => $date?->getTimestamp(),
			'state' => $state->value,
		];

		if ($withTime)
		{
			$result['withTime'] = true;
		}

		if ($hasText)
		{
			$result['text'] = $text;
		}

		if ($style !== null)
		{
			$result['style'] = $style->value;
		}

		if ($size !== DeadlineSize::Xs)
		{
			$result['size'] = $size->value;
		}

		return $result;
	}

	/**
	 * @param array|null $viewer the attributes ui.viewer opens the file by, as ItemAttributes::toVueBind()
	 *   gives them; the data attributes alone reach the client
	 */
	public static function file(
		string $name,
		?int $size = null,
		?string $url = null,
		?string $previewUrl = null,
		?array $viewer = null,
	): array
	{
		$result = array_filter(
			[
				'name' => $name,
				'size' => $size,
				'url' => $url,
				'previewUrl' => $previewUrl,
			],
			static fn($value) => $value !== null && $value !== '',
		);

		$attributes = array_filter(
			$viewer ?? [],
			static fn($value, $key) => is_string($key) && str_starts_with($key, 'data-') && is_scalar($value),
			ARRAY_FILTER_USE_BOTH,
		);
		if (!empty($attributes))
		{
			$result['viewer'] = array_map('strval', $attributes);
		}

		return $result;
	}

	public static function image(string $src, ?string $alt = null): array
	{
		return array_filter(
			[
				'src' => $src,
				'alt' => $alt,
			],
			static fn($value) => $value !== null && $value !== '',
		);
	}

	/**
	 * @param int|null $done items done out of $total, such as checklist items: the cell shows them
	 *   in place of the percent when both are given
	 */
	public static function progress(
		float $value,
		ProgressStyle $style = ProgressStyle::Default,
		?int $done = null,
		?int $total = null,
	): array
	{
		$result = [
			'value' => (int)round(max(0, min(100, $value))),
			'style' => $style->value,
		];

		if ($done !== null && $total !== null)
		{
			$result['done'] = $done;
			$result['total'] = $total;
		}

		return $result;
	}

	/**
	 * People in two pills: the heads of a group, then its members. A pill shows three photos and
	 * counts the rest in «+N», together with the people a source counted beyond those it listed.
	 *
	 * @param list<array{id: int, name: string, avatar?: string, url?: string, type?: string}> $heads
	 *   as Value::user() gives them
	 * @param list<array{id: int, name: string, avatar?: string, url?: string, type?: string}> $members
	 * @param int|null $sort what a source keeping the rows on the page sorts by, the number of people
	 *   when not given
	 */
	public static function avatars(
		array $heads = [],
		array $members = [],
		int $headsMore = 0,
		int $membersMore = 0,
		?int $sort = null,
	): ?array
	{
		$count = count($heads) + count($members) + max(0, $headsMore) + max(0, $membersMore);
		if ($count === 0)
		{
			return null;
		}

		$result = ['value' => $sort ?? $count];
		if (!empty($heads))
		{
			$result['heads'] = array_values($heads);
		}

		if (!empty($members))
		{
			$result['members'] = array_values($members);
		}

		if ($headsMore > 0)
		{
			$result['headsMore'] = $headsMore;
		}

		if ($membersMore > 0)
		{
			$result['membersMore'] = $membersMore;
		}

		return $result;
	}

	/**
	 * A button of a cell. One with a url opens it in the slider; one without goes to the host of
	 * the grid as the event of a pressed button, named by its id.
	 */
	public static function button(
		string $text,
		?string $id = null,
		?string $url = null,
		ButtonStyle $style = ButtonStyle::Outline,
	): array
	{
		$result = ['text' => $text];
		if ($id !== null && $id !== '')
		{
			$result['id'] = $id;
		}

		if ($url !== null && $url !== '')
		{
			$result['url'] = $url;
		}

		if ($style !== ButtonStyle::Outline)
		{
			$result['style'] = $style->value;
		}

		return $result;
	}

	/**
	 * @param list<array{text: string, id?: string, url?: string, style?: string}> $buttons as
	 *   Value::button() gives them, in their order: the cell shows two, the rest in a menu
	 */
	public static function buttons(array $buttons): ?array
	{
		$buttons = array_values(array_filter(
			$buttons,
			static fn($button) => is_array($button) && ($button['text'] ?? '') !== '',
		));

		return empty($buttons) ? null : $buttons;
	}

	/**
	 * A state shown by a switch: a label beside it and a quieter caption under it, or the caption
	 * alone under the switch.
	 */
	public static function switch(bool $on, ?string $text = null, ?string $caption = null): array
	{
		return array_filter(
			[
				'on' => $on,
				'text' => $text,
				'caption' => $caption,
			],
			static fn($value) => $value !== null && $value !== '',
		);
	}

	/**
	 * A line of text and a quieter one under it, with the photos of people before them: three
	 * photos at most, the rest counted in «+N» with the people a source counted beyond the list.
	 *
	 * @param list<array{id: int, name: string, avatar?: string, url?: string, type?: string}> $users
	 *   as Value::user() gives them
	 * @param int|string|null $sort what a source keeping the rows on the page sorts by, such as
	 *   the timestamp of a date written in the text
	 */
	public static function twoLines(
		?string $text,
		?string $caption = null,
		array $users = [],
		int $more = 0,
		int|string|null $sort = null,
	): ?array
	{
		$result = array_filter(
			[
				'text' => $text,
				'caption' => $caption,
				'value' => $sort,
			],
			static fn($value) => $value !== null && $value !== '',
		);

		if (!empty($users))
		{
			$result['users'] = array_values($users);
		}

		if ($more > 0)
		{
			$result['more'] = $more;
		}

		return isset($result['text']) || isset($result['caption']) || isset($result['users']) || isset($result['more'])
			? $result
			: null;
	}

	/**
	 * The value of a custom cell goes to its client component as it is.
	 */
	public static function custom(array $data): array
	{
		return $data;
	}

	private static function getDeadlineState(Date $date): DeadlineState
	{
		if ($date instanceof DateTime && $date->getTimestamp() < time())
		{
			return DeadlineState::Overdue;
		}

		// Today and the day of a time are the user's, as the cell writes them; a date is a day of its own.
		$userOffset = (int)date('Z') + \CTimeZone::GetOffset();
		$today = new \DateTimeImmutable(gmdate('Y-m-d', time() + $userOffset));
		$day = $date instanceof DateTime
			? gmdate('Y-m-d', $date->getTimestamp() + $userOffset)
			: $date->format('Y-m-d');
		$days = (int)$today->diff(new \DateTimeImmutable($day))->format('%r%a');

		return match (true)
		{
			$days < 0 => DeadlineState::Overdue,
			$days === 0 => DeadlineState::Today,
			$days <= self::DEADLINE_SOON_DAYS => DeadlineState::Soon,
			default => DeadlineState::None,
		};
	}
}
