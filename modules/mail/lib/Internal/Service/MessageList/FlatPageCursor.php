<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\Message\Loader\MessageFilter;
use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

final class FlatPageCursor
{
	private const TYPE = 'flat';
	private const MAX_TOKEN_LENGTH = 256;

	private function __construct(
		public readonly ?DateTime $date,
		public readonly int $id,
		public readonly string $filterHash,
	)
	{
	}

	public static function fromFilter(?DateTime $date, int $id, MessageFilter $filter): self
	{
		return new self($date, $id, self::fingerprint($filter));
	}

	public function matchesFilter(MessageFilter $filter): bool
	{
		return hash_equals($this->filterHash, self::fingerprint($filter));
	}

	public function encode(): string
	{
		return base64_encode(Json::encode([
			't' => self::TYPE,
			'd' => $this->date?->getTimestamp(),
			'i' => $this->id,
			'f' => $this->filterHash,
		]));
	}

	public static function decode(string $token): ?self
	{
		if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH)
		{
			return null;
		}

		$decoded = base64_decode($token, true);
		if ($decoded === false)
		{
			return null;
		}

		try
		{
			$data = Json::decode($decoded);
		}
		catch (ArgumentException)
		{
			return null;
		}

		if (
			!is_array($data)
			|| ($data['t'] ?? null) !== self::TYPE
			|| !array_key_exists('d', $data)
			|| ($data['d'] !== null && !is_int($data['d']))
			|| !is_int($data['i'] ?? null)
			|| $data['i'] <= 0
			|| !is_string($data['f'] ?? null)
			|| preg_match('/\A[0-9a-f]{64}\z/', $data['f']) !== 1
		)
		{
			return null;
		}

		$date = $data['d'] === null ? null : DateTime::createFromTimestamp($data['d']);
		if ($date !== null && preg_match('/\A(?!0000)[0-9]{4}\z/', $date->format('Y')) !== 1)
		{
			return null;
		}

		return new self($date, $data['i'], $data['f']);
	}

	private static function fingerprint(MessageFilter $filter): string
	{
		return hash('sha256', serialize([
			self::TYPE,
			$filter->getUserId(),
			self::normalizeConditions($filter->getArray()),
		]));
	}

	private static function normalizeConditions(array $conditions): array
	{
		$fields = [];
		$groups = [];
		foreach ($conditions as $field => $value)
		{
			if (is_int($field) && is_array($value))
			{
				$groups[] = self::normalizeConditions($value);

				continue;
			}

			$value = self::normalizeValue($value);
			if (is_string($field) && is_array($value) && self::isSetCondition($field))
			{
				$value = self::sortSet($value);
			}
			$fields[$field] = $value;
		}

		// The order of children of a Boolean group does not change its selection.
		ksort($fields, SORT_STRING);

		return array_merge($fields, self::sortSet($groups));
	}

	private static function normalizeValue(mixed $value): mixed
	{
		if ($value instanceof DateTime)
		{
			return $value->getTimestamp();
		}

		return is_array($value) ? array_map(self::normalizeValue(...), $value) : $value;
	}

	private static function isSetCondition(string $field): bool
	{
		return str_starts_with($field, '@')
			|| str_starts_with($field, '!@')
			|| in_array($field, [
				QueryBuilder::FILTER_KEY_INCLUDE_BINDINGS,
				QueryBuilder::FILTER_KEY_EXCLUDE_BINDINGS,
				QueryBuilder::FILTER_KEY_CLASSIFICATION,
			], true)
		;
	}

	private static function sortSet(array $values): array
	{
		$set = [];
		foreach ($values as $value)
		{
			$set[serialize($value)] = $value;
		}
		ksort($set, SORT_STRING);

		return array_values($set);
	}
}
