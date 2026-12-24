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
 * form, scalars and arrays only, fit for a cache; build() trusts that form and makes the banner. check() goes
 * through the same checks and reports every fault rather than the first.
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
		[, $normalized] = $this->checkBanner($node, ManifestFaults::firstOnly());
		if ($normalized === null)
		{
			throw new \LogicException('A check that stops at the first fault gave no form');
		}

		return $normalized;
	}

	/**
	 * The checks of normalize() in the same order, each fault reported rather than the first thrown. The nodes
	 * inside a node of a wrong kind are not checked; the content of a step is checked whatever the codes.
	 */
	public function check(array $node): BannerCheck
	{
		$faults = ManifestFaults::all();
		[$code, $normalized] = $this->checkBanner($node, $faults);

		return new BannerCheck($faults->faults(), $code, $normalized);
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
	 * The checks of a banner in their order, each fault reported to the receiver.
	 *
	 * @return array{0: ?string, 1: NormalizedBanner|null} the code when its check passed, and the checked form
	 *     when the banner has no fault
	 * @throws ManifestException when the receiver throws the fault
	 */
	private function checkBanner(array $node, ManifestFaults $faults): array
	{
		self::checkKnownKeys($node, self::BANNER_KEYS, '', $faults);

		$code = self::checkCode($node['code'] ?? null, $faults);
		$placements = self::checkPlacements($node['placements'] ?? null, $faults);
		$schedule = self::optionalObject($node, 'schedule', '', $faults);
		if ($schedule !== null)
		{
			self::checkKnownKeys($schedule, self::SCHEDULE_KEYS, 'schedule', $faults);
		}

		$display = self::optionalObject($node, 'display', '', $faults);
		if ($display !== null)
		{
			self::checkKnownKeys($display, self::DISPLAY_KEYS, 'display', $faults);
		}

		[$steps, $contents] = $this->checkStepsAndContents($node, $faults);
		[$from, $to] = self::checkPeriod($schedule ?? [], $faults);
		$priority = self::checkPriority($node['priority'] ?? 0, $faults);
		$window = self::checkWindow($schedule['window'] ?? null, $faults);
		$limit = isset($display['limit']) ? self::checkLimit($display['limit'], $faults) : null;
		$dismiss = isset($display['onDismiss'])
			? self::checkDismiss($display['onDismiss'], $faults)
			: BannerDismissMode::Forever->value
		;
		$audienceNode = self::optionalObject($node, 'audience', '', $faults);
		$audience = $audienceNode === null
			? null
			: $this->conditions->checkGroup($audienceNode ?: ['allOf' => []], 'audience', $faults)
		;
		$analytics = self::checkAnalytics($node['analytics'] ?? null, $faults);

		$isValid = $faults->isEmpty()
			&& $code !== null
			&& $placements !== null
			&& $contents !== null
			&& $priority !== null
			&& $dismiss !== null
			&& $audience !== null
			&& $analytics !== null
		;
		if (!$isValid)
		{
			return [$code, null];
		}

		return [
			$code,
			[
				'code' => $code,
				'placements' => $placements,
				'priority' => $priority,
				'from' => $from,
				'to' => $to,
				'window' => $window,
				'limit' => $limit,
				'dismiss' => $dismiss,
				'audience' => $audience,
				'steps' => $steps,
				'contents' => $contents,
				'analytics' => $analytics,
			],
		];
	}

	/**
	 * Either steps, each with its own content, or one content for the whole banner. The kind, the keys and the
	 * content of every step come first, then the codes and conditions of the steps, then their contents by the
	 * index of the step: a step of a wrong kind drops out of the steps, and a bad or repeated code keeps no
	 * content from being checked.
	 *
	 * @return array{0: list<NormalizedStep>|null, 1: array<string, NormalizedContent>|null} the checked steps and
	 *     the contents by step code; null when they have a fault
	 * @throws ManifestException
	 */
	private function checkStepsAndContents(array $node, ManifestFaults $faults): array
	{
		$hasSteps = isset($node['steps']);
		$hasContent = isset($node['content']);
		if ($hasSteps && $hasContent)
		{
			$faults->add('content', 'a banner has either steps with their contents or one content');

			return [null, null];
		}

		if (!$hasSteps)
		{
			if (!$hasContent || !is_array($node['content']))
			{
				$faults->add('content', 'a banner without steps needs a content');

				return [null, null];
			}

			$content = self::checkContent($node['content'], 'content', $faults);

			return [null, $content === null ? null : [BannerDefinition::COMMON_CONTENT => $content]];
		}

		$steps = $node['steps'];
		if (!is_array($steps) || $steps === [] || !array_is_list($steps))
		{
			$faults->add('steps', 'steps must be a non-empty list');

			return [null, null];
		}

		$conditions = [];
		$contentNodes = [];
		$isValid = true;
		foreach ($steps as $index => $step)
		{
			$path = 'steps[' . $index . ']';
			if (!is_array($step))
			{
				$faults->add($path, 'a step must be an object');
				$isValid = false;

				continue;
			}

			$isValid = self::checkKnownKeys($step, self::STEP_KEYS, $path, $faults) && $isValid;
			if (!isset($step['content']) || !is_array($step['content']))
			{
				$faults->add($path . '.content', 'every step needs its content');
				$isValid = false;
			}
			else
			{
				$contentNodes[$index] = $step['content'];
			}

			$conditions[$index] = array_intersect_key($step, ['code' => true, 'when' => true]);
		}

		$normalizedSteps = $this->conditions->checkChoice($conditions, 'steps', $faults);
		$contents = [];
		foreach ($contentNodes as $index => $contentNode)
		{
			$content = self::checkContent($contentNode, 'steps[' . $index . '].content', $faults);
			if ($content === null)
			{
				$isValid = false;

				continue;
			}

			$contents[$index] = $content;
		}

		if (!$isValid || $normalizedSteps === null)
		{
			return [null, null];
		}

		// Every step is checked and none has dropped out, so a checked step stands at the index of its step.
		$contentsByCode = [];
		foreach ($normalizedSteps as $index => $normalizedStep)
		{
			$contentsByCode[$normalizedStep['code']] = $contents[$index];
		}

		return [$normalizedSteps, $contentsByCode];
	}

	/**
	 * Only the action is checked when the kind is bad: which keys and fields the content takes is not known.
	 *
	 * @return NormalizedContent|null
	 * @throws ManifestException
	 */
	private static function checkContent(array $content, string $path, ManifestFaults $faults): ?array
	{
		$kind = $content['kind'] ?? null;
		if (!is_string($kind) || !isset(self::FIELDS[$kind]))
		{
			$faults->add($path . '.kind', 'the kind must be one of ' . implode(', ', array_keys(self::FIELDS)));
			self::checkAction($content['action'] ?? null, $path . '.action', $faults);

			return null;
		}

		$fieldRules = self::FIELDS[$kind];
		$isValid = self::checkKnownKeys($content, ['kind', 'action', ...array_keys($fieldRules)], $path, $faults);

		$action = self::checkAction($content['action'] ?? null, $path . '.action', $faults);

		$fields = [];
		foreach ($fieldRules as $name => $isRequired)
		{
			if (!isset($content[$name]))
			{
				if ($isRequired)
				{
					$faults->add($path . '.' . $name, 'the field is required for "' . $kind . '"');
					$isValid = false;
				}

				continue;
			}

			$text = self::checkText($content[$name], $path . '.' . $name, $name === 'imageUrl', $faults);
			if ($text === null)
			{
				$isValid = false;

				continue;
			}

			$fields[$name] = $text;
		}

		return $isValid && $action !== null ? ['kind' => $kind, 'fields' => $fields, 'action' => $action] : null;
	}

	/**
	 * @return NormalizedAction|null
	 * @throws ManifestException
	 */
	private static function checkAction(mixed $action, string $path, ManifestFaults $faults): string|array|null
	{
		if (is_string($action) && in_array($action, self::ACTIONS, true))
		{
			return $action;
		}

		if (!is_array($action) || ($action['type'] ?? null) !== 'external')
		{
			$faults->add($path, 'expected a known action or an external link');

			return null;
		}

		$isValid = self::checkKnownKeys($action, ['type', 'url'], $path, $faults);
		$url = $action['url'] ?? null;
		if (!is_string($url) || !self::isSafeUrl($url, ['http', 'https']))
		{
			$faults->add($path . '.url', 'expected an absolute http or https URL without credentials');

			return null;
		}

		return $isValid ? ['type' => 'external', 'url' => $url] : null;
	}

	/**
	 * A string, or a dictionary of strings by language; the text of a bad language is not checked.
	 *
	 * @return NormalizedText|null
	 * @throws ManifestException
	 */
	private static function checkText(
		mixed $value,
		string $path,
		bool $isUrl,
		ManifestFaults $faults,
	): string|array|null
	{
		if (!is_array($value))
		{
			return self::isText($value, $path, $isUrl, $faults) ? $value : null;
		}

		if ($value === [])
		{
			$faults->add($path, 'a dictionary of texts must name a language');

			return null;
		}

		$texts = [];
		$isValid = true;
		foreach ($value as $languageId => $text)
		{
			if (!is_string($languageId) || preg_match(self::LANGUAGE_PATTERN, $languageId) !== 1)
			{
				$faults->add($path . '.' . $languageId, 'a language must match ' . self::LANGUAGE_PATTERN);
				$isValid = false;

				continue;
			}

			if (!self::isText($text, $path . '.' . $languageId, $isUrl, $faults))
			{
				$isValid = false;

				continue;
			}

			$texts[$languageId] = $text;
		}

		return $isValid ? $texts : null;
	}

	/**
	 * @phpstan-assert-if-true string $text
	 * @psalm-assert-if-true string $text
	 * @throws ManifestException
	 */
	private static function isText(mixed $text, string $path, bool $isUrl, ManifestFaults $faults): bool
	{
		if ($isUrl)
		{
			if (!is_string($text) || !self::isSafeUrl($text, ['https']))
			{
				$faults->add($path, 'an image must be an absolute https URL without credentials');

				return false;
			}

			return true;
		}

		if (!is_string($text) || $text === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH)
		{
			$faults->add(
				$path,
				'a text must be a non-empty string of ' . self::MAX_TEXT_LENGTH . ' characters at most',
			);

			return false;
		}

		return true;
	}

	/**
	 * @throws ManifestException
	 */
	private static function checkCode(mixed $code, ManifestFaults $faults): ?string
	{
		$isValid = is_string($code)
			&& strlen($code) <= self::MAX_CODE_LENGTH
			&& preg_match(self::CODE_PATTERN, $code) === 1
			&& DismissCode::tryFrom(BannerDefinition::dismissCodeOf($code)) !== null
		;
		if (!$isValid)
		{
			$faults->add(
				'code',
				'a code must match ' . self::CODE_PATTERN . ' and be ' . self::MAX_CODE_LENGTH . ' characters at most',
			);

			return null;
		}

		return $code;
	}

	/**
	 * @return list<string>|null
	 * @throws ManifestException
	 */
	private static function checkPlacements(mixed $placements, ManifestFaults $faults): ?array
	{
		if (!is_array($placements) || $placements === [] || !array_is_list($placements))
		{
			$faults->add('placements', 'placements must be a non-empty list');

			return null;
		}

		$checked = [];
		$isValid = true;
		foreach ($placements as $index => $placement)
		{
			if (!is_string($placement) || preg_match(self::PLACEMENT_PATTERN, $placement) !== 1)
			{
				$faults->add('placements[' . $index . ']', 'a placement must match ' . self::PLACEMENT_PATTERN);
				$isValid = false;

				continue;
			}

			$checked[] = $placement;
		}

		return $isValid ? array_values(array_unique($checked)) : null;
	}

	/**
	 * @throws ManifestException
	 */
	private static function checkPriority(mixed $priority, ManifestFaults $faults): ?int
	{
		if (!is_int($priority))
		{
			$faults->add('priority', 'the priority must be an integer');

			return null;
		}

		return $priority;
	}

	/**
	 * A bound is a moment of the wall time of the portal, YYYY-MM-DDTHH:MM, or a day, YYYY-MM-DD. A day
	 * starts the period at its midnight and, as the end, holds the day as a whole: the period ends at the
	 * midnight after it. The start is in the period, the end is not, so a period ending where or before it
	 * starts holds no moment and would keep the banner hidden for ever without a word.
	 *
	 * Whether the period is empty is not checked when a bound is bad.
	 *
	 * @return array{0: ?string, 1: ?string} the start and the end, both BannerDefinition::MOMENT_FORMAT
	 * @throws ManifestException
	 */
	private static function checkPeriod(array $schedule, ManifestFaults $faults): array
	{
		$from = self::checkBound($schedule['from'] ?? null, 'schedule.from', false, $faults);
		$to = self::checkBound($schedule['to'] ?? null, 'schedule.to', true, $faults);
		if ($from !== null && $to !== null && $from >= $to)
		{
			$faults->add('schedule', 'the period is empty');
		}

		return [$from, $to];
	}

	/**
	 * @param bool $isEnd whether a day stands for the midnight after it rather than its own
	 * @return string|null the bound, null when it is not given or bad
	 * @throws ManifestException
	 */
	private static function checkBound(mixed $bound, string $path, bool $isEnd, ManifestFaults $faults): ?string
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
			$faults->add($path, 'a bound must be YYYY-MM-DDTHH:MM or YYYY-MM-DD');

			return null;
		}

		return ($isEnd ? $day->modify('+1 day') : $day)->format(BannerDefinition::MOMENT_FORMAT);
	}

	/**
	 * The value read in the format, null unless the format writes it back as it was.
	 */
	private static function parseStrictly(string $format, string $value): ?\DateTimeImmutable
	{
		// createFromFormat() throws a ValueError on a NUL byte rather than failing
		if (str_contains($value, "\0"))
		{
			return null;
		}

		$parsed = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));

		return $parsed !== false && $parsed->format($format) === $value ? $parsed : null;
	}

	/**
	 * @return array{start: string, hours: int}|null
	 * @throws ManifestException
	 */
	private static function checkWindow(mixed $window, ManifestFaults $faults): ?array
	{
		if ($window === null)
		{
			return null;
		}

		if (!is_array($window))
		{
			$faults->add('schedule.window', 'a window must be {start: "HH:MM", hours}');

			return null;
		}

		$isValid = self::checkKnownKeys($window, self::WINDOW_KEYS, 'schedule.window', $faults);
		$start = $window['start'] ?? null;
		$hours = $window['hours'] ?? null;
		if (!is_string($start) || !is_int($hours) || TimeWindow::tryFrom($start, $hours) === null)
		{
			$faults->add('schedule.window', 'a window must start at "HH:MM" and last whole hours within one day');

			return null;
		}

		return $isValid ? ['start' => $start, 'hours' => $hours] : null;
	}

	/**
	 * The number of showings to a user over the whole period.
	 *
	 * @throws ManifestException
	 */
	private static function checkLimit(mixed $limit, ManifestFaults $faults): ?int
	{
		if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT)
		{
			$faults->add('display.limit', 'expected an integer from 1 to ' . self::MAX_LIMIT);

			return null;
		}

		return $limit;
	}

	/**
	 * @throws ManifestException
	 */
	private static function checkDismiss(mixed $dismiss, ManifestFaults $faults): ?string
	{
		if (!is_string($dismiss) || BannerDismissMode::tryFrom($dismiss) === null)
		{
			$faults->add(
				'display.onDismiss',
				'the dismissal must be one of ' . implode(', ', array_column(BannerDismissMode::cases(), 'value')),
			);

			return null;
		}

		return $dismiss;
	}

	/**
	 * @return array{tool: string, category: string, section: string}|null
	 * @throws ManifestException
	 */
	private static function checkAnalytics(mixed $analytics, ManifestFaults $faults): ?array
	{
		if (!is_array($analytics))
		{
			$faults->add('analytics', 'a banner needs its analytics');

			return null;
		}

		$isValid = self::checkKnownKeys($analytics, self::ANALYTICS_KEYS, 'analytics', $faults);
		$tool = self::checkAnalyticsField($analytics, 'tool', $faults);
		$category = self::checkAnalyticsField($analytics, 'category', $faults);
		$section = self::checkAnalyticsField($analytics, 'section', $faults);
		if (!$isValid || $tool === null || $category === null || $section === null)
		{
			return null;
		}

		return ['tool' => $tool, 'category' => $category, 'section' => $section];
	}

	/**
	 * @throws ManifestException
	 */
	private static function checkAnalyticsField(array $analytics, string $key, ManifestFaults $faults): ?string
	{
		$value = $analytics[$key] ?? null;
		if (!is_string($value) || $value === '' || mb_strlen($value) > self::MAX_TEXT_LENGTH)
		{
			$faults->add('analytics.' . $key, 'the field is required');

			return null;
		}

		return $value;
	}

	/**
	 * @return array<mixed>|null the object, empty when it is not given; null when it is not an object
	 * @throws ManifestException
	 */
	private static function optionalObject(array $node, string $key, string $path, ManifestFaults $faults): ?array
	{
		$value = $node[$key] ?? [];
		if (!is_array($value))
		{
			$faults->add(self::join($path, $key), 'must be an object');

			return null;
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
	 * @return bool whether every key of the node is known; each unknown one is a fault
	 * @throws ManifestException
	 */
	private static function checkKnownKeys(array $node, array $known, string $path, ManifestFaults $faults): bool
	{
		$isKnown = true;
		foreach (array_keys($node) as $key)
		{
			if (!in_array($key, $known, true))
			{
				$faults->add(self::join($path, (string)$key), 'unknown key');
				$isKnown = false;
			}
		}

		return $isKnown;
	}

	private static function join(string $path, string $key): string
	{
		return $path === '' ? $key : $path . '.' . $key;
	}
}
