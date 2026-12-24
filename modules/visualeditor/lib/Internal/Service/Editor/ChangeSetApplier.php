<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilities;
use Bitrix\VisualEditor\Public\Adapter\EditorRefusal;

final class ChangeSetApplier
{
	private const LOADING_TAGS = [
		'script', 'link', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'meta', 'param',
	];
	private const SVG_ANIMATION_TAGS = [
		'animate', 'set', 'animatemotion', 'animatetransform', 'animatecolor', 'discard',
	];
	private const SVG_ANIMATION_METADATA = ['aria-label', 'aria-description', 'role', 'title'];
	private const SVG_NUMERIC_PROPERTIES = [
		'opacity', 'fill-opacity', 'stroke-opacity', 'stroke-width', 'x', 'y', 'cx', 'cy', 'r', 'rx', 'ry',
		'width', 'height',
	];
	private const SVG_COLOR_PROPERTIES = ['fill', 'stroke'];
	private const SVG_ANIMATION_VALUES = ['from', 'to', 'by', 'values'];
	private const SVG_NUMBER = '[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?';
	private const UNQUOTED_ATTRIBUTE_VALUE = '/^[^' . HtmlSourceParser::ECMASCRIPT_WHITESPACE . '"\'=<>\x60]+\z/u';

	public function __construct(
		private readonly ?ChangeSetValidator $validator = null,
		private readonly HtmlSourceParser $parser = new HtmlSourceParser(),
	)
	{
	}

	public function apply(
		string $baselineHtml,
		array $changeSet,
		EditorCapabilities $capabilities = new EditorCapabilities(),
	): Result
	{
		$validator = $this->validator ?? new ChangeSetValidator($this->parser);
		$envelope = $validator->validateEnvelope($changeSet, $capabilities);
		if (!$envelope->isSuccess())
		{
			return $envelope;
		}
		if ($capabilities->verifyBaseVersion)
		{
			$baseVersion = substr(sha1($baselineHtml), 0, 12);
			if (!hash_equals($baseVersion, $changeSet['baseVersion']))
			{
				return $this->error('stale-version', ['version' => $baseVersion]);
			}
		}

		$file = HtmlCharset::decode($baselineHtml, $this->parser->parse(...));
		$html = $file['text'];
		$elements = null;
		$getElements = function () use ($html, &$elements): array {
			return $elements ??= $this->parser->parse($html);
		};
		$slideChanges = null;
		$validation = $validator->validate(
			$changeSet,
			function (array $operation) use ($html, $getElements): bool {
				$element = is_int($operation['id']) ? ($getElements()[$operation['id']] ?? null) : null;
				if ($element === null || $element['closeStart'] < $element['openEnd'])
				{
					return false;
				}
				$before = substr(
					$html,
					$element['openEnd'],
					$element['closeStart'] - $element['openEnd'],
				);

				return $this->hasUnchangedMarkup($before, $operation['html']);
			},
			$capabilities,
			function (array $operation) use ($html, $getElements, $validator, &$slideChanges): ?bool {
				$slideChanges ??= new SlideChanges($html, $getElements(), $this->parser->parse(...));

				return $slideChanges->check(
					$operation,
					$this->hasUnchangedMarkup(...),
					$validator->validateSlide(...),
				);
			},
			sourceHtml: $html,
		);
		if (!$validation->isSuccess())
		{
			return $validation;
		}
		$operations = $validation->getData()['operations'];
		if ($operations !== [] && !$file['multibyte'] && in_array($file['charset'], ['utf-16le', 'utf-16be'], true))
		{
			return $this->error('write-rejected');
		}
		$elements = $operations === [] ? [] : $getElements();
		if ($file['multibyte'] && !HtmlCharset::canEncodePayload($operations, $html, $elements))
		{
			return $this->error('write-rejected');
		}
		foreach ($operations as $operation)
		{
			$element = is_int($operation['id']) ? ($elements[$operation['id']] ?? null) : null;
			if ($element === null)
			{
				continue;
			}
			if (
				($operation['type'] === 'setInnerHTML' && in_array($element['tag'], HtmlSourceParser::RAW_TEXT_TAGS, true))
				|| ($operation['type'] === 'setAttr' && !$this->canSetAttribute($element, $operation))
			)
			{
				return $this->error('write-rejected');
			}
		}

		$result = $this->applyOperations($html, $elements, $operations);
		if (array_key_exists('linkEdit', $changeSet) && $result['skipped'] !== [])
		{
			return $this->error('write-rejected');
		}
		$html = $result['html'];
		$encoded = $html === $file['text']
			? $baselineHtml
			: HtmlCharset::encodeChange($html, $baselineHtml, $file, $this->parser->parse(...));
		if ($encoded === null)
		{
			return $this->error('write-rejected');
		}

		return (new Result())->setData([
			'html' => $encoded,
			'version' => substr(sha1($encoded), 0, 12),
			'applied' => $result['applied'],
			'skipped' => $result['skipped'],
		]);
	}

	/** Applies source edits after operation validation, without checking a change-set envelope. */
	public function applyOperations(string $html, array $elements, array $operations): array
	{
		$submittedCount = count($operations);
		$edits = [];
		$skipped = [];
		$innerIds = [];
		foreach ($operations as $operation)
		{
			$element = is_int($operation['id']) ? ($elements[$operation['id']] ?? null) : null;
			if ($element !== null && $operation['type'] === 'setInnerHTML'
				&& !$element['isVoid'] && !$element['selfClosing'])
			{
				$innerIds[$operation['id']] = true;
			}
		}
		$operations = array_merge($operations, $this->lazyCompanions($elements, $operations));
		foreach ($operations as $index => $operation)
		{
			$element = is_int($operation['id']) ? ($elements[$operation['id']] ?? null) : null;
			if ($element === null)
			{
				if ($index < $submittedCount)
				{
					$skipped[] = ['op' => $operation, 'reason' => 'unknown-id'];
				}
				continue;
			}
			if ($element['inTemplate'])
			{
				if ($index < $submittedCount)
				{
					$skipped[] = ['op' => $operation, 'reason' => 'in-template'];
				}
				continue;
			}
			$parentId = $element['parentId'];
			while ($parentId !== null)
			{
				if (isset($innerIds[$parentId]))
				{
					if ($index < $submittedCount)
					{
						$skipped[] = ['op' => $operation, 'reason' => 'ancestor-setInnerHTML'];
					}
					continue 2;
				}
				$parentId = $elements[$parentId]['parentId'] ?? null;
			}
			$target = $operation['type'] === 'setInnerHTML'
				? 'content:' . $element['id']
				: 'attr:' . $element['id'] . ':' . HtmlSourceParser::normalizeAttributeName($operation['name'])
			;
			if ($operation['type'] === 'setInnerHTML')
			{
				$innerEdit = $this->innerHtmlEdit($element, $operation['html']);
				$operationEdits = $innerEdit === null ? [] : [$innerEdit];
			}
			else
			{
				$operationEdits = $this->attributeEdits($element, $operation['name'], $operation['value']);
			}
			if ($operationEdits === [])
			{
				if ($index < $submittedCount)
				{
					$skipped[] = ['op' => $operation, 'reason' => $operation['type'] === 'setAttr'
						? 'attribute-not-found' : 'void-element'];
				}
				continue;
			}
			foreach ($operationEdits as $edit)
			{
				$edit['target'] = $target;
				$edit['index'] = $index;
				$edit['op'] = $operation;
				$edits[] = $edit;
			}
		}

		usort($edits, static fn(array $left, array $right): int =>
			($right['start'] <=> $left['start']) ?: (($right['end'] <=> $left['end'])
				?: ($left['index'] <=> $right['index'])));
		$boundary = strlen($html);
		$accepted = [];
		$targets = [];
		$applied = [];
		$rejected = [];
		foreach ($edits as $edit)
		{
			if (isset($rejected[$edit['index']]))
			{
				continue;
			}
			if ($edit['end'] > $boundary || (isset($targets[$edit['target']])
				&& $targets[$edit['target']] !== $edit['index']))
			{
				$rejected[$edit['index']] = true;
				if ($edit['index'] < $submittedCount)
				{
					$skipped[] = ['op' => $edit['op'], 'reason' => 'overlapping-edit'];
				}
				continue;
			}
			$accepted[] = $edit;
			$targets[$edit['target']] = $edit['index'];
			$applied[$edit['index']] = true;
			$boundary = $edit['start'];
		}

		$fragments = [];
		$offset = 0;
		foreach (array_reverse($accepted) as $edit)
		{
			$fragments[] = substr($html, $offset, $edit['start'] - $offset);
			$fragments[] = $edit['text'];
			$offset = $edit['end'];
		}
		$fragments[] = substr($html, $offset);
		$html = implode('', $fragments);

		return ['html' => $html, 'applied' => count($applied), 'skipped' => $skipped, 'edits' => $accepted];
	}

	private function canSetAttribute(array $element, array $operation): bool
	{
		$tag = $element['tag'];
		if (in_array($tag, self::LOADING_TAGS, true))
		{
			return false;
		}
		if (!in_array($tag, self::SVG_ANIMATION_TAGS, true))
		{
			return true;
		}
		$name = HtmlSourceParser::normalizeAttributeName($operation['name']);
		if (in_array($name, self::SVG_ANIMATION_METADATA, true))
		{
			return true;
		}
		if (!in_array($tag, ['animate', 'set'], true)
			|| ($name !== 'dur' && !in_array($name, self::SVG_ANIMATION_VALUES, true)))
		{
			return false;
		}
		// Animation values write to a different attribute at render time.
		$properties = array_values(array_filter(
			$element['attributes'],
			static fn(array $attribute): bool => $attribute['name'] === 'attributename',
		));
		if (count($properties) !== 1)
		{
			return false;
		}
		$property = HtmlSourceParser::attributeValue($properties[0]);
		$isNumeric = in_array($property, self::SVG_NUMERIC_PROPERTIES, true);
		$isColor = in_array($property, self::SVG_COLOR_PROPERTIES, true);
		if (!$isNumeric && !$isColor)
		{
			return false;
		}

		$value = $operation['value'];
		if ($value === null)
		{
			return true;
		}
		if ($name === 'dur')
		{
			return preg_match('/^(?:indefinite|[0-9]+(?::[0-5][0-9])?:[0-5][0-9](?:\.[0-9]+)?'
				. '|[0-9]+(?:\.[0-9]+)?(?:h|min|s|ms)?)\z/', trim($value)) === 1;
		}
		$units = str_ends_with($property, 'opacity') ? '%?' : '(?:%|px|em|ex|cm|mm|in|pt|pc)?';
		$pattern = $isColor ? '/^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|[a-z]+)\z/i'
			: '/^' . self::SVG_NUMBER . $units . '\z/'
		;
		$values = $name === 'values' ? explode(';', $value) : [$value];
		foreach ($values as $part)
		{
			if (preg_match($pattern, trim($part)) !== 1)
			{
				return false;
			}
		}

		return true;
	}

	private function innerHtmlEdit(array $element, string $html): ?array
	{
		if (
			$element['isVoid']
			|| $element['selfClosing']
			|| $element['closeStart'] < $element['openEnd']
		)
		{
			return null;
		}

		return ['start' => $element['openEnd'], 'end' => $element['closeStart'], 'text' => $html];
	}

	private function hasUnchangedMarkup(string $before, string $after): bool
	{
		$beforeSignature = $this->markupSignature($before);

		return $beforeSignature !== null && $beforeSignature === $this->markupSignature($after);
	}

	private function markupSignature(string $html): ?array
	{
		$ranges = [];
		$frozen = [];
		foreach ($this->parser->parse($html) as $element)
		{
			$ranges[] = [$element['openStart'], $element['openEnd']];
			if (!$element['isVoid'] && !$element['selfClosing'] && !$element['implied']
				&& $element['end'] > $element['closeStart'])
			{
				$ranges[] = [$element['closeStart'], $element['end']];
			}
			$tag = $element['tag'];
			if ($element['inTemplate'] || $tag === 'template'
				|| in_array($tag, HtmlSourceParser::RAW_TEXT_TAGS, true)
				|| (!ChangeSetValidator::isAllowedMarkupTag($tag) && !in_array($tag, ['nav', 'button'], true)))
			{
				$frozen[] = [$element['openEnd'], $element['closeStart']];
			}
		}
		$matchCount = preg_match_all(
			'~<!--(?:-?>|[\s\S]*?(?:-->|\z))|<![^>]*>'
			. '|<\?[\s\S]*?(?:\?>|\z)|<%[\s\S]*?(?:%>|\z)|</\s*[^>]*>~',
			$html,
			$markup,
			PREG_OFFSET_CAPTURE,
		);
		if ($matchCount === false)
		{
			return null;
		}

		foreach ($markup[0] as [$text, $start])
		{
			$ranges[] = [$start, $start + strlen($text)];
		}
		usort($ranges, static fn(array $left, array $right): int =>
			($left[0] <=> $right[0]) ?: ($right[1] <=> $left[1]));

		$parts = [];
		$cursor = 0;
		$frozenIndex = 0;
		$frozenEnd = -1;
		$length = strlen($html);
		$ranges[] = [$length, $length];
		foreach ($ranges as [$start, $end])
		{
			if ($start < $cursor)
			{
				continue;
			}
			while (isset($frozen[$frozenIndex]) && $frozen[$frozenIndex][0] <= $cursor)
			{
				$frozenEnd = max($frozenEnd, $frozen[$frozenIndex++][1]);
			}
			$parts[] = $frozenEnd >= $start ? substr($html, $cursor, $start - $cursor) : null;
			$parts[] = substr($html, $start, $end - $start);
			$cursor = $end;
		}
		array_pop($parts);

		return $parts;
	}

	private function lazyCompanions(array $elements, array $operations): array
	{
		$specified = [];
		foreach ($operations as $operation)
		{
			if ($operation['type'] === 'setAttr' && is_int($operation['id']))
			{
				$specified[$operation['id']][HtmlSourceParser::normalizeAttributeName($operation['name'])] = true;
			}
		}
		$added = [];
		$addedSources = [];
		foreach ($operations as $operation)
		{
			$element = is_int($operation['id']) ? ($elements[$operation['id']] ?? null) : null;
			if (
				$operation['type'] !== 'setAttr'
				|| HtmlSourceParser::normalizeAttributeName($operation['name']) !== 'src'
				|| !is_string($operation['value'])
				|| ($element['tag'] ?? null) !== 'img'
			)
			{
				continue;
			}
			$candidates = [$element];
			if (($elements[$element['parentId']]['tag'] ?? null) === 'picture')
			{
				foreach ($elements as $source)
				{
					if ($source['tag'] === 'source' && $source['parentId'] === $element['parentId'])
					{
						$candidates[] = $source;
					}
				}
			}
			foreach ($candidates as $candidate)
			{
				foreach ($candidate['attributes'] as $attribute)
				{
					$name = $attribute['name'];
					$isSource = $candidate['tag'] === 'img'
						&& in_array($name, ['data-src', 'data-lazy-src', 'data-original', 'data-lazy', 'data-echo'], true);
					$isSourceSet = in_array($name, ['data-srcset', 'data-lazy-srcset', 'data-original-set'], true);
					if (
						isset($specified[$candidate['id']][$name]) || isset($addedSources[$candidate['id']][$name])
						|| (!$isSource && !$isSourceSet)
					)
					{
						continue;
					}
					if ($candidate['tag'] === 'source')
					{
						$addedSources[$candidate['id']][$name] = true;
					}
					$added[] = [
						'type' => 'setAttr',
						'id' => $candidate['id'],
						'name' => $name,
						'value' => $isSource ? $operation['value'] : null,
					];
				}
			}
		}

		return $added;
	}

	private function attributeEdits(array $element, string $name, ?string $value): array
	{
		$lowerName = HtmlSourceParser::normalizeAttributeName($name);
		$edits = [];
		foreach ($element['attributes'] as $attribute)
		{
			if ($attribute['name'] !== $lowerName)
			{
				continue;
			}
			if ($value !== null)
			{
				return [$this->attributeEdit($attribute, $value)];
			}
			$start = $attribute['start'];
			$raw = $element['raw'];
			$openStart = $element['openStart'];
			$after = $raw[$attribute['end'] - $openStart] ?? null;
			if ($after !== null && str_contains(HtmlSourceParser::HTML_WHITESPACE . '>', $after))
			{
				while ($start > $openStart && str_contains(HtmlSourceParser::HTML_WHITESPACE, $raw[$start - $openStart - 1]))
				{
					$start--;
				}
			}
			$edits[] = [
				'start' => $start,
				'end' => $attribute['end'],
				'text' => '',
			];
		}
		if ($value === null)
		{
			return $edits;
		}

		$attributes = $element['attributes'];
		$insertAt = $attributes[array_key_last($attributes)]['end'] ?? $element['tagNameEnd'];

		return [[
			'start' => $insertAt,
			'end' => $insertAt,
			'text' => ' ' . $name . '="' . $this->escapeAttribute($value) . '"',
		]];
	}

	private function attributeEdit(array $attribute, string $value): array
	{
		$quote = $attribute['quote'];
		$escaped = $this->escapeAttribute($value, $quote === '' ? '"' : $quote);
		if (
			$quote !== ''
			|| ($attribute['valueStart'] !== null && preg_match(self::UNQUOTED_ATTRIBUTE_VALUE, $escaped) === 1)
		)
		{
			return [
				'start' => $attribute['valueStart'],
				'end' => $attribute['valueEnd'],
				'text' => $escaped,
			];
		}

		return [
			'start' => $attribute['start'],
			'end' => $attribute['end'],
			'text' => $attribute['rawName'] . '="' . $escaped . '"',
		];
	}

	private function escapeAttribute(string $value, string $quote = '"'): string
	{
		return str_replace(
			['&', "\r", $quote],
			['&amp;', '&#13;', $quote === "'" ? '&#39;' : '&quot;'],
			$value,
		);
	}

	private function error(string $code, ?array $customData = null): Result
	{
		Loc::loadMessages(__FILE__);
		$message = (string)Loc::getMessage(
			$code === 'stale-version' ? 'VISUALEDITOR_STALE_VERSION' : 'VISUALEDITOR_CHANGESET_REJECTED',
		);

		return (new Result())->addError(new EditorRefusal($message, $code, $message, $customData));
	}
}
