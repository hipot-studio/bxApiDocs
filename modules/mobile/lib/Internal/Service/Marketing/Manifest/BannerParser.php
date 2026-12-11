<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

use Bitrix\Main\ArgumentException;
use Bitrix\Mobile\Internal\Dismiss\DismissCode;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerContent;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDismissMode;
use Bitrix\Mobile\Internal\Service\Marketing\Time\TimeWindow;

/**
 * A banner of a manifest, schema v1:
 * {code, placements[], priority?, schedule?: {from?, to?, window?: {start, hours}}, display?: {limit?: positive-int,
 * onDismiss?: day|forever}, audience?, steps[]: [{code, when?, content}] | content, analytics: {tool, category,
 * section}}.
 *
 * A key whose value is null is a key not given: an optional node takes its default, a required one is
 * missing. Any node the schema does not know rejects the banner: a banner shown to the wrong audience or
 * with a button that does nothing is worse than none. normalize() checks the node and returns its checked
 * form, scalars and arrays only, fit for a cache; build() trusts that form and makes the banner.
 *
 * @phpstan-import-type NormalizedGroup from ConditionParser
 * @phpstan-import-type NormalizedStep from ConditionParser
 * @phpstan-type NormalizedText string|array<string, string>
 * @phpstan-type NormalizedAction string|array{type: 'external', url: string}
 * @phpstan-type NormalizedContent array{
 *     kind: string,
 *     fields: array<string, NormalizedText>,
 *     action: NormalizedAction,
 * }
 * @phpstan-type NormalizedBanner array{
 *     code: string,
 *     placements: list<string>,
 *     priority: int,
 *     from: ?string,
 *     to: ?string,
 *     window: array{start: string, hours: int}|null,
 *     limit: ?int,
 *     dismiss: string,
 *     audience: NormalizedGroup,
 *     steps: list<NormalizedStep>|null,
 *     contents: array<string, NormalizedContent>,
 *     analytics: array{tool: string, category: string, section: string},
 * }
 */
final class BannerParser
{
	public const MAX_CODE_LENGTH = 43;
	public const MAX_TEXT_LENGTH = 512;
	public const MAX_URL_LENGTH = 2048;

	/** The largest integer the mobile client reads exactly: 2^53 - 1. */
	public const MAX_LIMIT = 9007199254740991;

	private const CODE_PATTERN = '/^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*)+$/D';
	public const PLACEMENT_PATTERN = '/^[a-z][a-zA-Z0-9]*(\.[a-z][a-zA-Z0-9]*)+$/D';
	private const LANGUAGE_PATTERN = '/^[a-z]{2}$/D';

	private const BANNER_KEYS = [
		'code',
		'placements',
		'priority',
		'schedule',
		'display',
		'audience',
		'steps',
		'content',
		'analytics',
	];
	private const SCHEDULE_KEYS = ['from', 'to', 'window'];
	private const WINDOW_KEYS = ['start', 'hours'];
	private const DISPLAY_KEYS = ['limit', 'onDismiss'];
	private const STEP_KEYS = ['code', 'when', 'content'];
	private const ANALYTICS_KEYS = ['tool', 'category', 'section'];

	/** Fields of each kind => whether the field is required. */
	private const FIELDS = [
		BannerContent::KIND_TEXT => ['title' => true, 'description' => false, 'button' => true],
		BannerContent::KIND_IMAGE => ['imageUrl' => true, 'accessibilityDescription' => true],
	];

	private const ACTIONS = [
		BannerContent::ACTION_TASKS_CREATE,
		BannerContent::ACTION_INTRANET_INVITE,
		BannerContent::ACTION_MORE_GO_TO_WEB,
	];

	private const DATE_FORMAT = 'Y-m-d';

	private readonly ConditionParser $conditions;

	public function __construct(?ConditionParser $conditions = null)
	{
		$this->conditions = $conditions ?? new ConditionParser();
	}

	/**
	 * @throws ManifestException
	 * @throws ArgumentException
	 */
	public function parse(array $node, string $source, int $order): BannerDefinition
	{
		return $this->build($this->normalize($node), $source, $order);
	}

	/**
	 * @return NormalizedBanner the checked form of the banner
	 * @throws ManifestException
	 */
	public function normalize(array $node): array
	{
		self::assertKnownKeys($node, self::BANNER_KEYS, '');

		$code = self::normalizeCode($node['code'] ?? null);
		$placements = self::normalizePlacements($node['placements'] ?? null);
		$schedule = self::optionalObject($node, 'schedule', '');
		self::assertKnownKeys($schedule, self::SCHEDULE_KEYS, 'schedule');
		$display = self::optionalObject($node, 'display', '');
		self::assertKnownKeys($display, self::DISPLAY_KEYS, 'display');

		[$steps, $contents] = $this->normalizeStepsAndContents($node);
		[$from, $to] = self::normalizePeriod($schedule);

		return [
			'code' => $code,
			'placements' => $placements,
			'priority' => self::normalizePriority($node['priority'] ?? 0),
			'from' => $from,
			'to' => $to,
			'window' => self::normalizeWindow($schedule['window'] ?? null),
			'limit' => isset($display['limit']) ? self::normalizeLimit($display['limit']) : null,
			'dismiss' => isset($display['onDismiss'])
				? self::normalizeDismiss($display['onDismiss'])
				: BannerDismissMode::Forever->value,
			'audience' => $this->conditions->normalizeGroup(
				self::optionalObject($node, 'audience', '') ?: ['allOf' => []],
				'audience',
			),
			'steps' => $steps,
			'contents' => $contents,
			'analytics' => self::normalizeAnalytics($node['analytics'] ?? null),
		];
	}

	/**
	 * @param NormalizedBanner $normalized the form normalize() returned
	 * @throws ArgumentException
	 */
	public function build(array $normalized, string $source, int $order): BannerDefinition
	{
		$window = $normalized['window'];
		$contents = array_map(
			static fn(array $content): BannerContent => new BannerContent(
				$content['kind'],
				$content['fields'],
				$content['action'],
			),
			$normalized['contents'],
		);

		return new BannerDefinition(
			$normalized['code'],
			$normalized['placements'],
			$normalized['priority'],
			$normalized['from'],
			$normalized['to'],
			$window === null ? null : TimeWindow::tryFrom($window['start'], $window['hours']),
			$normalized['limit'],
			BannerDismissMode::from($normalized['dismiss']),
			$this->conditions->buildGroup($normalized['audience']),
			$normalized['steps'] === null
				? null
				: $this->conditions->buildChoice(BannerDefinition::CHOICE_STEP, $normalized['steps']),
			$contents,
			$normalized['analytics'],
			$source,
			$order,
		);
	}

	/**
	 * Either steps, each with its own content, or one content for the whole banner.
	 *
	 * @return array{0: list<NormalizedStep>|null, 1: array<string, NormalizedContent>} the checked steps and the
	 *     contents by step code
	 * @throws ManifestException
	 */
	private function normalizeStepsAndContents(array $node): array
	{
		$hasSteps = isset($node['steps']);
		$hasContent = isset($node['content']);
		if ($hasSteps && $hasContent)
		{
			throw new ManifestException('content', 'a banner has either steps with their contents or one content');
		}

		if (!$hasSteps)
		{
			if (!$hasContent || !is_array($node['content']))
			{
				throw new ManifestException('content', 'a banner without steps needs a content');
			}

			return [null, [BannerDefinition::COMMON_CONTENT => self::normalizeContent($node['content'], 'content')]];
		}

		$steps = $node['steps'];
		if (!is_array($steps) || $steps === [] || !array_is_list($steps))
		{
			throw new ManifestException('steps', 'steps must be a non-empty list');
		}

		$conditions = [];
		$contents = [];
		foreach ($steps as $index => $step)
		{
			$path = 'steps[' . $index . ']';
			if (!is_array($step))
			{
				throw new ManifestException($path, 'a step must be an object');
			}

			self::assertKnownKeys($step, self::STEP_KEYS, $path);
			if (!isset($step['content']) || !is_array($step['content']))
			{
				throw new ManifestException($path . '.content', 'every step needs its content');
			}

			unset($step['content']);
			$conditions[$index] = $step;
		}

		$normalizedSteps = $this->conditions->normalizeChoice($conditions, 'steps');
		foreach ($normalizedSteps as $index => $normalizedStep)
		{
			$contents[$normalizedStep['code']] = self::normalizeContent(
				$steps[$index]['content'],
				'steps[' . $index . '].content',
			);
		}

		return [$normalizedSteps, $contents];
	}

	/**
	 * @return NormalizedContent
	 * @throws ManifestException
	 */
	private static function normalizeContent(array $content, string $path): array
	{
		$kind = $content['kind'] ?? null;
		if (!is_string($kind) || !isset(self::FIELDS[$kind]))
		{
			throw new ManifestException(
				$path . '.kind',
				'the kind must be one of ' . implode(', ', array_keys(self::FIELDS)),
			);
		}

		$fieldRules = self::FIELDS[$kind];
		self::assertKnownKeys($content, ['kind', 'action', ...array_keys($fieldRules)], $path);

		$action = self::normalizeAction($content['action'] ?? null, $path . '.action');

		$fields = [];
		foreach ($fieldRules as $name => $isRequired)
		{
			if (!isset($content[$name]))
			{
				if ($isRequired)
				{
					throw new ManifestException($path . '.' . $name, 'the field is required for "' . $kind . '"');
				}

				continue;
			}

			$fields[$name] = self::normalizeText($content[$name], $path . '.' . $name, $name === 'imageUrl');
		}

		return ['kind' => $kind, 'fields' => $fields, 'action' => $action];
	}

	/**
	 * @return NormalizedAction
	 * @throws ManifestException
	 */
	private static function normalizeAction(mixed $action, string $path): string|array
	{
		if (is_string($action) && in_array($action, self::ACTIONS, true))
		{
			return $action;
		}

		if (!is_array($action) || ($action['type'] ?? null) !== 'external')
		{
			throw new ManifestException($path, 'expected a known action or an external link');
		}

		self::assertKnownKeys($action, ['type', 'url'], $path);
		$url = $action['url'] ?? null;
		if (!is_string($url) || !self::isSafeUrl($url, ['http', 'https']))
		{
			throw new ManifestException($path . '.url', 'expected an absolute http or https URL without credentials');
		}

		return ['type' => 'external', 'url' => $url];
	}

	/**
	 * A string, or a dictionary of strings by language.
	 *
	 * @return NormalizedText
	 * @throws ManifestException
	 */
	private static function normalizeText(mixed $value, string $path, bool $isUrl): string|array
	{
		if (!is_array($value))
		{
			self::assertText($value, $path, $isUrl);

			return $value;
		}

		if ($value === [])
		{
			throw new ManifestException($path, 'a dictionary of texts must name a language');
		}

		$texts = [];
		foreach ($value as $languageId => $text)
		{
			if (!is_string($languageId) || preg_match(self::LANGUAGE_PATTERN, $languageId) !== 1)
			{
				throw new ManifestException(
					$path . '.' . $languageId,
					'a language must match ' . self::LANGUAGE_PATTERN,
				);
			}

			self::assertText($text, $path . '.' . $languageId, $isUrl);
			$texts[$languageId] = $text;
		}

		return $texts;
	}

	/**
	 * @phpstan-assert string $text
	 * @psalm-assert string $text
	 * @throws ManifestException
	 */
	private static function assertText(mixed $text, string $path, bool $isUrl): void
	{
		if ($isUrl)
		{
			if (!is_string($text) || !self::isSafeUrl($text, ['https']))
			{
				throw new ManifestException($path, 'an image must be an absolute https URL without credentials');
			}

			return;
		}

		if (!is_string($text) || $text === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH)
		{
			throw new ManifestException(
				$path,
				'a text must be a non-empty string of ' . self::MAX_TEXT_LENGTH . ' characters at most',
			);
		}
	}

	/**
	 * @throws ManifestException
	 */
	private static function normalizeCode(mixed $code): string
	{
		$isValid = is_string($code)
			&& strlen($code) <= self::MAX_CODE_LENGTH
			&& preg_match(self::CODE_PATTERN, $code) === 1
			&& DismissCode::tryFrom(BannerDefinition::dismissCodeOf($code)) !== null
		;
		if (!$isValid)
		{
			throw new ManifestException(
				'code',
				'a code must match ' . self::CODE_PATTERN . ' and be ' . self::MAX_CODE_LENGTH . ' characters at most',
			);
		}

		return $code;
	}

	/**
	 * @return list<string>
	 * @throws ManifestException
	 */
	private static function normalizePlacements(mixed $placements): array
	{
		if (!is_array($placements) || $placements === [] || !array_is_list($placements))
		{
			throw new ManifestException('placements', 'placements must be a non-empty list');
		}

		$checked = [];
		foreach ($placements as $index => $placement)
		{
			if (!is_string($placement) || preg_match(self::PLACEMENT_PATTERN, $placement) !== 1)
			{
				throw new ManifestException(
					'placements[' . $index . ']',
					'a placement must match ' . self::PLACEMENT_PATTERN,
				);
			}

			$checked[] = $placement;
		}

		return array_values(array_unique($checked));
	}

	/**
	 * @throws ManifestException
	 */
	private static function normalizePriority(mixed $priority): int
	{
		if (!is_int($priority))
		{
			throw new ManifestException('priority', 'the priority must be an integer');
		}

		return $priority;
	}

	/**
	 * A bound is a moment of the wall time of the portal, YYYY-MM-DDTHH:MM, or a day, YYYY-MM-DD. A day
	 * starts the period at its midnight and, as the end, holds the day as a whole: the period ends at the
	 * midnight after it. The start is in the period, the end is not, so a period ending where or before it
	 * starts holds no moment and would keep the banner hidden for ever without a word.
	 *
	 * @return array{0: ?string, 1: ?string} the start and the end, both BannerDefinition::MOMENT_FORMAT
	 * @throws ManifestException
	 */
	private static function normalizePeriod(array $schedule): array
	{
		$from = self::normalizeBound($schedule['from'] ?? null, 'schedule.from', false);
		$to = self::normalizeBound($schedule['to'] ?? null, 'schedule.to', true);
		if ($from !== null && $to !== null && $from >= $to)
		{
			throw new ManifestException('schedule', 'the period is empty');
		}

		return [$from, $to];
	}

	/**
	 * @param bool $isEnd whether a day stands for the midnight after it rather than its own
	 * @throws ManifestException
	 */
	private static function normalizeBound(mixed $bound, string $path, bool $isEnd): ?string
	{
		if ($bound === null)
		{
			return null;
		}

		if (is_string($bound) && self::parseStrictly(BannerDefinition::MOMENT_FORMAT, $bound) !== null)
		{
			return $bound;
		}

		$day = is_string($bound) ? self::parseStrictly(self::DATE_FORMAT, $bound) : null;
		if ($day === null)
		{
			throw new ManifestException($path, 'a bound must be YYYY-MM-DDTHH:MM or YYYY-MM-DD');
		}

		return ($isEnd ? $day->modify('+1 day') : $day)->format(BannerDefinition::MOMENT_FORMAT);
	}

	/**
	 * The value read in the format, null unless the format writes it back as it was.
	 */
	private static function parseStrictly(string $format, string $value): ?\DateTimeImmutable
	{
		$parsed = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));

		return $parsed !== false && $parsed->format($format) === $value ? $parsed : null;
	}

	/**
	 * @return array{start: string, hours: int}|null
	 * @throws ManifestException
	 */
	private static function normalizeWindow(mixed $window): ?array
	{
		if ($window === null)
		{
			return null;
		}

		if (!is_array($window))
		{
			throw new ManifestException('schedule.window', 'a window must be {start: "HH:MM", hours}');
		}

		self::assertKnownKeys($window, self::WINDOW_KEYS, 'schedule.window');
		$start = $window['start'] ?? null;
		$hours = $window['hours'] ?? null;
		if (!is_string($start) || !is_int($hours) || TimeWindow::tryFrom($start, $hours) === null)
		{
			throw new ManifestException(
				'schedule.window',
				'a window must start at "HH:MM" and last whole hours within one day',
			);
		}

		return ['start' => $start, 'hours' => $hours];
	}

	/**
	 * The number of showings to a user over the whole period.
	 *
	 * @throws ManifestException
	 */
	private static function normalizeLimit(mixed $limit): int
	{
		if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT)
		{
			throw new ManifestException('display.limit', 'expected an integer from 1 to ' . self::MAX_LIMIT);
		}

		return $limit;
	}

	/**
	 * @throws ManifestException
	 */
	private static function normalizeDismiss(mixed $dismiss): string
	{
		if (!is_string($dismiss) || BannerDismissMode::tryFrom($dismiss) === null)
		{
			throw new ManifestException(
				'display.onDismiss',
				'the dismissal must be one of ' . implode(', ', array_column(BannerDismissMode::cases(), 'value')),
			);
		}

		return $dismiss;
	}

	/**
	 * @return array{tool: string, category: string, section: string}
	 * @throws ManifestException
	 */
	private static function normalizeAnalytics(mixed $analytics): array
	{
		if (!is_array($analytics))
		{
			throw new ManifestException('analytics', 'a banner needs its analytics');
		}

		self::assertKnownKeys($analytics, self::ANALYTICS_KEYS, 'analytics');
		$normalized = [];
		foreach (self::ANALYTICS_KEYS as $key)
		{
			$value = $analytics[$key] ?? null;
			if (!is_string($value) || $value === '' || mb_strlen($value) > self::MAX_TEXT_LENGTH)
			{
				throw new ManifestException('analytics.' . $key, 'the field is required');
			}

			$normalized[$key] = $value;
		}

		return $normalized;
	}

	/**
	 * @throws ManifestException
	 */
	private static function optionalObject(array $node, string $key, string $path): array
	{
		$value = $node[$key] ?? [];
		if (!is_array($value))
		{
			throw new ManifestException(self::join($path, $key), 'must be an object');
		}

		return $value;
	}

	/**
	 * An absolute URL every device may be sent to: of one of the schemes, at most MAX_URL_LENGTH bytes, without
	 * credentials, spaces, control characters or a backslash, on a host of letters, digits, dots and hyphens.
	 *
	 * @param list<string> $schemes in lower case
	 */
	private static function isSafeUrl(string $url, array $schemes): bool
	{
		if (strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\\x00-\\x20\\x7f\\\\\\\\]/', $url))
		{
			return false;
		}

		$parts = parse_url($url);

		return is_array($parts)
			&& in_array(strtolower($parts['scheme'] ?? ''), $schemes, true)
			&& preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/iD', $parts['host'] ?? '') === 1
			&& !isset($parts['user'])
			&& !isset($parts['pass']);
	}

	/**
	 * @param string[] $known
	 * @throws ManifestException
	 */
	private static function assertKnownKeys(array $node, array $known, string $path): void
	{
		foreach (array_keys($node) as $key)
		{
			if (!in_array($key, $known, true))
			{
				throw new ManifestException(self::join($path, (string)$key), 'unknown key');
			}
		}
	}

	private static function join(string $path, string $key): string
	{
		return $path === '' ? $key : $path . '.' . $key;
	}
}
