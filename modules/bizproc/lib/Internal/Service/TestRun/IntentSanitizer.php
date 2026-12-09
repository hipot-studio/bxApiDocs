<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class IntentSanitizer
{
	public const MASK = '***';
	public const MAX_VALUE_CHARS = 4000;
	public const MAX_VALUES_PER_ITEM = 20;
	public const MAX_BLOCK_BYTES = 24576;

	private const TARGET_CLASSES = ['empty', 'not_computed', 'users', 'contact', 'url', 'id', 'text'];
	private const FIELD_KINDS = ['text', 'pairs', 'json', 'files', 'set'];
	private const JSON_OPTIONS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	private const SENSITIVE_KEY_PARTS = ['token', 'secret', 'password', 'passwd'];
	private const SENSITIVE_KEY_WORDS = ['key', 'auth', 'authorization', 'apikey', 'privatekey'];
	private const MAX_ESCAPED_CHAR_BYTES = 6;
	private const USERINFO_PASSWORD = '#(\b[a-z][a-z0-9+.-]*://[^/\s:@"]*):([^/\s@"]+)@#i';
	private const USERINFO_USER = '#(\b[a-z][a-z0-9+.-]*://)([A-Za-z0-9_-]{20,})(?=(?::[^/\s@"]*)?@)#i';
	private const REST_WEBHOOK_TOKEN = '#(/rest/\d+/)([^/?\#\s"]+)#i';
	private const BOT_TOKEN = '#(\bbot\d+:)([A-Za-z0-9_-]+)#';
	private const SLACK_HOOK = '#(hooks\.slack\.com/services/)([^/?\#\s"]+)/([^/?\#\s"]+)/([^/?\#\s"]+)#i';
	private const QUERY_PARAM = '/(^|[?&#])([^=&#\s?"]+)=([^&#\s"]*)/';
	private const LONG_TOKEN = '/(?<![A-Za-z0-9_@-])[A-Za-z0-9_-]{20,}(?![A-Za-z0-9_@-])/';
	private const JSON_PAIR = '/"([^"\\\\]*)"(\s*:\s*)("(?:[^"\\\\]|\\\\.)*"?|-?\d[\d.eE+-]*|true)/';
	private const JSON_NAME_VALUE_PAIR =
		'/("name"\s*:\s*"([^"\\\\]*)"\s*,\s*"value"\s*:\s*)("(?:[^"\\\\]|\\\\.)*"?|-?\d[\d.eE+-]*|true)/i';

	public static function sanitize(mixed $block): ?array
	{
		if (!is_array($block))
		{
			return null;
		}

		$targets = self::sanitizeItems($block['targets'] ?? null, 'id', 'class', self::TARGET_CLASSES);
		$fields = self::sanitizeItems($block['fields'] ?? null, 'label', 'kind', self::FIELD_KINDS);
		if (!$targets && !$fields)
		{
			return null;
		}

		$result = ['targets' => $targets, 'fields' => $fields];
		if (($block['truncated'] ?? null) === true)
		{
			$result['truncated'] = true;
		}

		return self::fitBudget($result);
	}

	public static function maskTree(array $tree): array
	{
		$pairValueKey = self::sensitivePairValueKeyOf($tree);
		foreach ($tree as $key => $value)
		{
			$isSensitive = is_string($key) && ($key === $pairValueKey || self::isSensitiveKey($key));
			if ($isSensitive && !\CBPHelper::isEmptyValue($value))
			{
				$tree[$key] = self::MASK;
			}
			elseif (is_array($value))
			{
				$tree[$key] = self::maskTree($value);
			}
			elseif (is_string($value))
			{
				$tree[$key] = self::maskText($value);
			}
		}

		return $tree;
	}

	private static function sensitivePairValueKeyOf(array $tree): ?string
	{
		$keys = [];
		foreach (array_keys($tree) as $key)
		{
			if (is_string($key))
			{
				$keys[strtolower($key)] = $key;
			}
		}

		$name = isset($keys['name'], $keys['value']) ? $tree[$keys['name']] : null;

		return is_string($name) && self::isSensitiveKey($name) ? $keys['value'] : null;
	}

	private static function sanitizeItems(mixed $items, string $nameKey, string $typeKey, array $types): array
	{
		if (!is_array($items))
		{
			return [];
		}

		$result = [];
		foreach ($items as $item)
		{
			$name = is_array($item) ? ($item[$nameKey] ?? null) : null;
			$type = is_array($item) ? ($item[$typeKey] ?? null) : null;
			if (!is_string($name) || \CBPHelper::isEmptyValue($name) || !in_array($type, $types, true))
			{
				continue;
			}

			$values = [];
			foreach (is_array($item['values'] ?? null) ? $item['values'] : [] as $value)
			{
				$value = self::sanitizeValue($value, $type);
				if ($value !== null)
				{
					$values[] = $value;
				}
			}

			$more = max(0, is_int($item['more'] ?? null) ? $item['more'] : 0)
				+ max(0, count($values) - self::MAX_VALUES_PER_ITEM);
			$sanitized = [
				$nameKey => $name,
				$typeKey => $type,
				'values' => array_slice($values, 0, self::MAX_VALUES_PER_ITEM),
			];
			if ($more > 0)
			{
				$sanitized['more'] = $more;
			}

			$result[] = $sanitized;
		}

		return $result;
	}

	private static function sanitizeValue(mixed $value, string $type): ?array
	{
		$text = is_array($value) ? ($value['text'] ?? null) : null;
		if (!is_string($text) && !is_int($text) && !is_float($text))
		{
			return null;
		}

		$text = (string)$text;
		$key = is_string($value['key'] ?? null) ? $value['key'] : null;
		$text = match (true)
		{
			$key !== null && self::isSensitiveKey($key) && !\CBPHelper::isEmptyValue($text) => self::MASK,
			$type === 'files' => $text,
			$type === 'json' => self::maskJson($text),
			default => self::maskText($text),
		};

		$length = mb_strlen($text);
		$fullLength = is_int($value['full_length'] ?? null) ? $value['full_length'] : 0;
		if ($length > self::MAX_VALUE_CHARS)
		{
			$fullLength = max($fullLength, $length);
			$text = self::cut($text, self::MAX_VALUE_CHARS);
		}

		$result = ['text' => $text];
		if ($key !== null)
		{
			$result['key'] = $key;
		}

		if ($fullLength > mb_strlen($text))
		{
			$result['full_length'] = $fullLength;
		}

		return $result;
	}

	private static function fitBudget(array $block): ?array
	{
		while (($overflow = strlen(Json::encode($block)) - self::MAX_BLOCK_BYTES) > 0)
		{
			$block['truncated'] = true;
			$list = $block['fields'] ? 'fields' : 'targets';
			$count = count($block['targets']) + count($block['fields']);
			if ($count === 0)
			{
				return null;
			}

			$item = $count > 1 ? null : self::shrinkItem($block[$list][0], $overflow);
			if ($item === null)
			{
				array_pop($block[$list]);
			}
			else
			{
				$block[$list][0] = $item;
			}
		}

		return ($block['targets'] || $block['fields']) ? $block : null;
	}

	private static function shrinkItem(array $item, int $overflow): ?array
	{
		if (count($item['values']) > 1)
		{
			array_pop($item['values']);
			$item['more'] = ($item['more'] ?? 0) + 1;

			return $item;
		}

		$value = $item['values'][0] ?? null;
		if ($value === null || $value['text'] === '')
		{
			return null;
		}

		$length = mb_strlen($value['text']);
		$value['full_length'] ??= $length;
		$value['text'] = self::cut(
			$value['text'],
			max(0, $length - (int)ceil($overflow / self::MAX_ESCAPED_CHAR_BYTES)),
		);
		$item['values'][0] = $value;

		return $item;
	}

	private static function cut(string $text, int $length): string
	{
		return rtrim(mb_substr($text, 0, $length), '*');
	}

	private static function maskJson(string $text): string
	{
		try
		{
			$decoded = Json::decode($text);
			if (is_array($decoded))
			{
				$text = Json::encode(self::maskTree($decoded), self::JSON_OPTIONS);
			}
		}
		catch (ArgumentException)
		{
		}

		return self::maskText(self::maskJsonPairs($text));
	}

	private static function maskJsonPairs(string $text): string
	{
		$text = (string)preg_replace_callback(
			self::JSON_PAIR,
			static function (array $match): string
			{
				return self::isSensitiveKey($match[1]) && trim($match[3], '"') !== ''
					? '"' . $match[1] . '"' . $match[2] . '"' . self::MASK . '"'
					: $match[0];
			},
			$text,
		);

		return (string)preg_replace_callback(
			self::JSON_NAME_VALUE_PAIR,
			static fn(array $match): string => self::isSensitiveKey($match[2]) && trim($match[3], '"') !== ''
				? $match[1] . '"' . self::MASK . '"'
				: $match[0],
			$text,
		);
	}

	private static function maskText(string $text): string
	{
		$text = (string)preg_replace(
			[self::USERINFO_PASSWORD, self::REST_WEBHOOK_TOKEN, self::BOT_TOKEN, self::SLACK_HOOK],
			[
				'$1:' . self::MASK . '@',
				'$1' . self::MASK,
				'$1' . self::MASK,
				'$1' . implode('/', [self::MASK, self::MASK, self::MASK]),
			],
			$text,
		);
		$text = (string)preg_replace_callback(
			self::USERINFO_USER,
			static fn(array $match): string => self::looksLikeToken($match[2]) ? $match[1] . self::MASK : $match[0],
			$text,
		);
		$text = (string)preg_replace_callback(
			self::QUERY_PARAM,
			static fn(array $match): string => self::isSensitiveKey(rawurldecode($match[2])) && $match[3] !== ''
				? $match[1] . $match[2] . '=' . self::MASK
				: $match[0],
			$text,
		);

		return (string)preg_replace_callback(
			self::LONG_TOKEN,
			static fn(array $match): string => self::looksLikeToken($match[0]) ? self::MASK : $match[0],
			$text,
		);
	}

	private static function looksLikeToken(string $text): bool
	{
		return preg_match('/[A-Za-z]/', $text) === 1 && preg_match('/\d/', $text) === 1;
	}

	private static function isSensitiveKey(string $key): bool
	{
		$lowerKey = strtolower($key);
		foreach (self::SENSITIVE_KEY_PARTS as $part)
		{
			if (str_contains($lowerKey, $part))
			{
				return true;
			}
		}

		$words = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $key);
		$segments = preg_split('/[^a-z0-9]+/', strtolower((string)$words));
		$segments[] = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '', $key));

		return (bool)array_intersect($segments, self::SENSITIVE_KEY_WORDS);
	}
}
