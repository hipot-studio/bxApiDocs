<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class LinkChanges
{
	private const CTA_UNLINK = 'unlink-relinkable';
	private const CTA_RELINK = 'relink';
	private const SOURCE_UNLINK = 'unlink-source';
	private const ACTIVATE_ANCHOR = 'activate-anchor';
	private const CTA_MARKER = 'data-retouch-link-source';
	private const UNLINK_KINDS = ['unlink', 'undo-unlink', self::CTA_UNLINK, 'undo-' . self::CTA_UNLINK,
		self::SOURCE_UNLINK, 'undo-' . self::SOURCE_UNLINK];
	private const LINK_KINDS = ['wrap', 'retarget', 'button', 'undo', self::CTA_RELINK, 'undo-' . self::CTA_RELINK,
		self::ACTIVATE_ANCHOR, 'undo-' . self::ACTIVATE_ANCHOR, ...self::UNLINK_KINDS];
	private const INLINE = ['b', 'i', 'u', 'em', 'strong', 'span', 'br'];
	private const BUTTON_ATTRIBUTES = [
		'class', 'id', 'title', 'lang', 'dir', 'aria-label', 'aria-labelledby', 'aria-describedby',
		'style', 'tabindex', 'type',
	];
	private const UNLINK_ATTRIBUTES = [
		'class', 'id', 'title', 'lang', 'dir', 'aria-label', 'aria-labelledby', 'aria-describedby', 'style',
	];
	private const NAVIGATION_ATTRIBUTES = ['href', 'target', 'rel', 'tabindex'];
	private const TEXT_SCAN_BYTES = 4096;
	private const FORBIDDEN_TARGETS = ['html', 'head', 'script', 'style', 'title', 'meta', 'link', 'base', 'template'];

	public function __construct(private readonly HtmlSourceParser $parser = new HtmlSourceParser())
	{
	}

	public function validate(string $source, array $changeSet): Result
	{
		if (!array_key_exists('linkEdit', $changeSet))
		{
			return (new Result())->setData(['applicable' => false]);
		}
		$descriptor = $changeSet['linkEdit'];
		if (!$this->descriptorValid($descriptor) || !is_array($changeSet['ops'] ?? null)
			|| (array_key_exists('source', $changeSet) && $changeSet['source'] !== 'editor'))
		{
			return $this->invalid();
		}
		$ops = $changeSet['ops'];
		$undo = str_starts_with($descriptor['kind'], 'undo');
		$needsPreview = $undo || ($ops[0]['type'] ?? null) === 'setInnerHTML';
		$sourceElements = $this->parser->parse($source);
		$preview = $needsPreview ? $this->apply($source, $ops, $sourceElements) : null;
		if ($needsPreview && $preview === null)
		{
			return $this->invalid();
		}
		$before = $undo ? $preview['html'] : $source;
		$elements = $undo ? $preview['elements'] : $sourceElements;
		$element = $this->sourceElement($elements, $descriptor['sourceId']);
		if ($element === null)
		{
			return $this->invalid();
		}
		if ($descriptor['kind'] === 'undo')
		{
			$kind = $descriptor['range'] !== null ? 'wrap' : ($element['tag'] === 'button' ? 'button' : 'retarget');
		}
		else
		{
			$kind = $undo ? substr($descriptor['kind'], 5) : $descriptor['kind'];
		}
		$range = $kind === 'wrap' ? $this->range($before, $elements, $element, $descriptor['range']) : null;
		if ($kind === 'wrap' && $range === null)
		{
			return $this->invalid();
		}
		// A wrap inserts one element at the source boundary; other link kinds retain the anchor ID.
		$anchorId = $range === null ? $element['id'] : count(array_filter(
			$elements, static fn(array $item): bool => $item['openStart'] < $range[0],
		)) + 1;
		$href = null;
		if (!in_array($kind, self::UNLINK_KINDS, true))
		{
			if ($preview === null)
			{
				$href = $ops[0]['value'] ?? null;
			}
			else
			{
				$anchor = ($undo ? $sourceElements : $preview['elements'])[$anchorId] ?? null;
				$href = ($anchor['tag'] ?? null) === 'a' ? $this->value($anchor, 'href') : null;
			}
			if (!is_string($href))
			{
				return $this->invalid();
			}
		}
		unset($sourceElements, $preview);
		$forward = $descriptor;
		$forward['kind'] = $kind;
		if ($undo && $forward['target'] !== null)
		{
			$target = $forward['target'];
			if ($target['created'])
			{
				$forward['target']['id'] -= (int)($kind === 'wrap' && $target['id'] > $anchorId);
			}
			else
			{
				$forward['target']['id'] = null;
				foreach ($elements as $item)
				{
					if ($this->value($item, 'id') === $target['fragment'])
					{
						$forward['target']['id'] = $item['id'];
						break;
					}
				}
			}
		}
		$plan = $this->plan($before, $forward, $href, $elements, $range);
		if ($plan === null || ($undo
			? $plan['html'] !== $source || $plan['inverse'] !== $ops
				|| $plan['targetId'] !== ($descriptor['target']['id'] ?? null)
			: $plan['ops'] !== $ops))
		{
			return $this->invalid();
		}
		return (new Result())->setData(['applicable' => true, 'operations' => $ops]);
	}

	private function keys(mixed $value, array $keys): bool
	{
		return is_array($value) && count($value) === count($keys) && array_diff($keys, array_keys($value)) === [];
	}

	private function descriptorValid(mixed $value): bool
	{
		if (!$this->keys($value, ['version', 'kind', 'sourceId', 'target', 'range']) || $value['version'] !== 1
			|| !in_array($value['kind'], self::LINK_KINDS, true)
			|| !is_int($value['sourceId']) || $value['sourceId'] < 1)
		{
			return false;
		}
		$range = $value['range'];
		if ($range !== null && (!$this->keys($range, ['start', 'end']) || !is_int($range['start'])
			|| !is_int($range['end']) || $range['start'] < 0 || $range['end'] <= $range['start']))
		{
			return false;
		}
		if (($value['kind'] === 'wrap' && $range === null)
			|| (!in_array($value['kind'], ['wrap', 'undo'], true) && $range !== null))
		{
			return false;
		}
		$target = $value['target'];
		if (in_array($value['kind'], self::UNLINK_KINDS, true) && $target !== null)
		{
			return false;
		}
		return $target === null || ($this->keys($target, ['id', 'fragment', 'created'])
			&& is_int($target['id']) && $target['id'] > 0 && is_string($target['fragment'])
			&& is_bool($target['created']));
	}

	private function value(array $element, string $name): ?string
	{
		foreach ($element['attributes'] as $attribute)
		{
			if ($attribute['name'] === $name)
			{
				return HtmlSourceParser::attributeValue($attribute);
			}
		}
		return null;
	}

	private function hasAttribute(array $element, string $name): bool
	{
		return count(array_filter($element['attributes'], static fn(array $attribute): bool =>
			$attribute['name'] === $name)) > 0;
	}

	private function isStatic(array $element, bool $button = false): bool
	{
		foreach ($element['attributes'] as $attribute)
		{
			$name = $attribute['name'];
			if (preg_match('/^on|^data-bx|^form|^(?:disabled|inert|autofocus)$/', $name)
				|| preg_match('/^(?:role|aria-pressed|aria-expanded|aria-controls|data-action|x-on|v-on|@)/', $name)
				|| ($button && !in_array($name, self::BUTTON_ATTRIBUTES, true)))
			{
				return false;
			}
		}
		if (!$button)
		{
			return true;
		}
		if (($this->hasAttribute($element, 'type') && $this->value($element, 'type') !== 'button')
			|| ($this->hasAttribute($element, 'tabindex') && $this->value($element, 'tabindex') !== '0'))
		{
			return false;
		}
		$style = $this->value($element, 'style');
		return !$this->hasAttribute($element, 'style') || $this->safeStyle($style);
	}

	private function safeStyle(?string $style): bool
	{
		return $style !== null && !preg_match('~[<\\\\]|/\*|url\s*\(|expression\s*\(|@|behavior\s*:|-moz-binding~i', $style);
	}

	private function sourceElement(array $elements, int $id): ?array
	{
		$element = $elements[$id] ?? null;
		return $element === null || $element['inTemplate'] || $element['implied']
			|| in_array($element['tag'], HtmlSourceParser::RAW_TEXT_TAGS, true)
			|| $element['closeStart'] < $element['openEnd'] || $element['end'] <= $element['closeStart']
			? null : $element;
	}

	private function descends(array $elements, array $element, array $ancestor): bool
	{
		while (true)
		{
			if ($element['id'] === $ancestor['id'])
			{
				return true;
			}
			$element = $elements[$element['parentId']] ?? null;
			if ($element === null)
			{
				return false;
			}
		}
	}

	private function hrefSafe(mixed $href, ?array $target): bool
	{
		if (!is_string($href) || preg_match('/[\x00-\x20\x7f<>\\\\]/', $href))
		{
			return false;
		}
		if ($target !== null)
		{
			return $href === '#' . rawurlencode($target['fragment']);
		}
		if (preg_match('~^https?://(\[[^\]]+\]|[^:/?\#]+)(?::([0-9]{1,5}))?(?:[/?\#][\s\S]*)?$~iD',
			$href, $match) !== 1 || (isset($match[2]) && $match[2] !== '' && (int)$match[2] > 65535))
		{
			return false;
		}
		$host = $match[1];
		if ($host[0] === '[')
		{
			$address = substr($host, 1, -1);
			if (str_contains($address, '.'))
			{
				$colon = strrpos($address, ':');
				if ($colon === false || !$this->ipv4(substr($address, $colon + 1)))
				{
					return false;
				}
				$address = substr($address, 0, $colon + 1) . '0:0';
			}
			$halves = explode('::', $address);
			if (count($halves) > 2)
			{
				return false;
			}
			$groups = [];
			foreach ($halves as $half)
			{
				if ($half !== '')
				{
					array_push($groups, ...explode(':', $half));
				}
			}
			foreach ($groups as $group)
			{
				if (preg_match('/^[0-9a-f]{1,4}$/iD', $group) !== 1)
				{
					return false;
				}
			}
			return count($halves) === 1 ? count($groups) === 8 : count($groups) < 8;
		}
		if (preg_match('/^[0-9.]+$/D', $host) === 1)
		{
			return $this->ipv4($host);
		}
		$domain = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
		if (strlen($domain) > 253)
		{
			return false;
		}
		foreach (explode('.', $domain) as $label)
		{
			if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $label) !== 1)
			{
				return false;
			}
		}
		return true;
	}

	private function restorableHref(?string $href): bool
	{
		if ($href === null)
		{
			return true;
		}
		if (preg_match('/[\x00-\x20\x7f<>\\\\]/', $href))
		{
			return false;
		}
		if (str_starts_with($href, '//'))
		{
			return $this->hrefSafe('https:' . $href, null);
		}
		if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href))
		{
			return $this->hrefSafe($href, null);
		}
		return true;
	}

	private function ipv4(string $host): bool
	{
		$octets = explode('.', $host);
		if (count($octets) !== 4)
		{
			return false;
		}
		foreach ($octets as $octet)
		{
			if (preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $octet) !== 1 || (int)$octet > 255)
			{
				return false;
			}
		}
		return true;
	}

	private function preservesAttribute(string $name, bool $authorAnchor = false): bool
	{
		return in_array($name, self::UNLINK_ATTRIBUTES, true) || ($authorAnchor && $name === 'data-author');
	}

	private function unlinkReplacement(string $source, array $elements, array $element, bool $preserveAnchor): ?string
	{
		$href = $this->value($element, 'href');
		if ($element['tag'] !== 'a' || $href === null || !$this->restorableHref($href))
		{
			return null;
		}
		foreach ($elements as $item)
		{
			if ($item['id'] !== $element['id'] && $this->descends($elements, $item, $element)
				&& !in_array($item['tag'], self::INLINE, true))
			{
				return null;
			}
		}
		$seen = [];
		$attributes = [];
		$navigation = [];
		foreach ($element['attributes'] as $attribute)
		{
			$name = $attribute['name'];
			$value = HtmlSourceParser::attributeValue($attribute);
			if (isset($seen[$name])
				|| ($name === 'style' && !$this->safeStyle($value))
				|| ($name === 'id' && preg_match('/^__ve|^data-ve/i', $value ?? ''))
				|| ($name === 'class' && preg_match('/(?:^|\s)__ve/', $value ?? '')))
			{
				return null;
			}
			$seen[$name] = true;
			if ($this->preservesAttribute($name, $preserveAnchor))
			{
				$attributes[] = substr($source, $attribute['start'], $attribute['end'] - $attribute['start']);
			}
			elseif (!in_array($name, self::NAVIGATION_ATTRIBUTES, true)
				|| ($name === 'target' && preg_match('/^_(?:self|blank)$/iD', $value ?? '') !== 1)
				|| ($name === 'tabindex' && !in_array($value, ['0', '-1'], true)))
			{
				return null;
			}
			elseif ($preserveAnchor)
			{
				$start = $attribute['start'];
				while ($start > $element['openStart'] && str_contains(" \t\r\n\f", $source[$start - 1]))
				{
					$start--;
				}
				$navigation[] = [$start - $element['openStart'], $attribute['end'] - $element['openStart'], ''];
			}
		}
		$content = substr($source, $element['openEnd'], $element['closeStart'] - $element['openEnd']);
		if ($preserveAnchor)
		{
			if (!$this->ctaSourceSafe($source, $elements, $element, true, true))
			{
				return null;
			}
			$anchor = substr($source, $element['openStart'], $element['end'] - $element['openStart']);
			return $attributes ? $this->splice($anchor, $navigation) : $content;
		}
		return $attributes ? '<span ' . implode(' ', $attributes) . '>' . $content . '</span>' : $content;
	}

	private function ctaAttributes(string $source, array $element, bool $allowMarker, bool $authorAnchor = false): ?array
	{
		$entries = [];
		$seen = [];
		foreach ($element['attributes'] as $attribute)
		{
			$name = $attribute['name'];
			$value = HtmlSourceParser::attributeValue($attribute) ?? '';
			if (isset($seen[$name]))
			{
				return null;
			}
			$seen[$name] = true;
			if ($allowMarker && $name === self::CTA_MARKER && $value === '1')
			{
				continue;
			}
			if (!$this->preservesAttribute($name, $authorAnchor)
				|| ($name === 'style' && !$this->safeStyle($value))
				|| ($name === 'id' && preg_match('/^__ve|^data-ve/i', $value))
				|| ($name === 'class' && preg_match('/(?:^|\s)__ve/', $value)))
			{
				return null;
			}
			$entries[] = substr($source, $attribute['start'], $attribute['end'] - $attribute['start']);
		}
		return $entries;
	}

	private function authorAnchorHasText(string $source, array $element, array $children): bool
	{
		$tags = [];
		foreach ($children as $child)
		{
			$tags[] = [$child['openStart'], $child['openEnd']];
			if ($child['tag'] !== 'br')
			{
				$tags[] = [$child['closeStart'], $child['end']];
			}
		}
		usort($tags, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
		$limit = $element['closeStart'];
		$tags[] = [$limit, $limit];
		$offset = $element['openEnd'];
		$hasText = false;
		foreach ($tags as [$start, $end])
		{
			if ($start < $offset || $end > $limit)
			{
				return false;
			}
			$gap = substr($source, $offset, $start - $offset);
			$parts = preg_split('/(<!--[\s\S]*?-->)/', $gap, flags: PREG_SPLIT_DELIM_CAPTURE);
			if ($parts === false)
			{
				return false;
			}
			foreach ($parts as $index => $part)
			{
				if ($index % 2 === 1)
				{
					if (preg_match('/^(?:>|->)|<!--|--!>/', substr($part, 4, -3)))
					{
						return false;
					}
					continue;
				}
				if (preg_match('~<[!?/a-z]~i', $part))
				{
					return false;
				}
				if (!$hasText)
				{
					$hasText = $this->hasAnchorText($part);
				}
			}
			$offset = $end;
		}

		return $hasText;
	}

	private function hasAnchorText(string $text): bool
	{
		$offset = 0;
		$nonWhitespace = '/[^\s\p{Z}\x{FEFF}]/u';
		foreach (HtmlSourceParser::textReferences($text) as $start => [$length, $value])
		{
			if (preg_match($nonWhitespace, substr($text, $offset, $start - $offset))
				|| preg_match($nonWhitespace, $value))
			{
				return true;
			}
			$offset = $start + $length;
		}

		return preg_match($nonWhitespace, substr($text, $offset)) === 1;
	}

	private function ctaSourceSafe(
		string $source,
		array $elements,
		array $element,
		bool $markup,
		bool $authorAnchor = false,
	): bool
	{
		$parent = $this->sourceElement($elements, $element['parentId'] ?? 0);
		$allowedParents = [
			'address', 'article', 'aside', 'b', 'blockquote', 'body', 'caption', 'dd', 'details', 'div',
			'dt', 'em', 'fieldset', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
			'header', 'i', 'li', 'main', 'nav', 'p', 'section', 'small', 'span', 'strong', 'td', 'th', 'u',
		];
		if ($parent === null || !in_array($parent['tag'], $allowedParents, true))
		{
			return false;
		}
		for ($at = $parent; $at !== null; $at = $elements[$at['parentId']] ?? null)
		{
			if (!$this->isStatic($at) || preg_match('/^(a|audio|button|form|iframe|label|map|math|object|picture|select|summary|svg|textarea|video)$/',
				$at['tag'])
				|| $this->hasAttribute($at, 'contenteditable') || $this->hasAttribute($at, 'tabindex')
				|| $this->hasAttribute($at, 'aria-haspopup') || $this->hasAttribute($at, self::CTA_MARKER))
			{
				return false;
			}
		}

		if (!$authorAnchor)
		{
			$content = substr($source, $element['openEnd'], $element['closeStart'] - $element['openEnd']);
			$text = $markup ? preg_replace('/<[^>]*>/', '', $content) : $content;
			$decoded = HtmlSourceParser::attributeValue(['rawValue' => $text]) ?? '';
			if (!preg_match('/[^\s\p{Z}\x{FEFF}]/u', $decoded))
			{
				return false;
			}
			if (!$markup)
			{
				return !str_contains($content, '<');
			}
			if (str_contains($content, '<!--'))
			{
				return false;
			}
		}
		$children = [];
		foreach ($elements as $item)
		{
			if ($item['id'] === $element['id'] || !$this->descends($elements, $item, $element))
			{
				continue;
			}
			if (!in_array($item['tag'], self::INLINE, true)
				|| ($item['tag'] !== 'br' && $this->sourceElement($elements, $item['id']) === null)
				|| $this->ctaAttributes($source, $item, false) === null)
			{
				return false;
			}
			$children[] = $item;
		}

		return !$authorAnchor || $this->authorAnchorHasText($source, $element, $children);
	}

	private function sameCtaStructure(array $before, array $after, int $sourceId, string $nextTag): bool
	{
		if (count($before) !== count($after))
		{
			return false;
		}
		foreach ($before as $id => $original)
		{
			$item = $after[$id] ?? null;
			if ($item === null || $item['id'] !== $original['id'] || $item['parentId'] !== $original['parentId']
				|| $item['tag'] !== ($id === $sourceId ? $nextTag : $original['tag']))
			{
				return false;
			}
		}
		return true;
	}

	private function sameUnwrappedStructure(array $before, array $after, array $anchor): bool
	{
		if (count($after) !== count($before) - 1)
		{
			return false;
		}
		$sourceId = $anchor['id'];
		foreach ($before as $id => $original)
		{
			if ($id === $sourceId)
			{
				continue;
			}
			$item = $after[$id > $sourceId ? $id - 1 : $id] ?? null;
			$parent = $original['parentId'] === $sourceId ? $anchor['parentId'] : $original['parentId'];
			$parent = $parent > $sourceId ? $parent - 1 : $parent;
			if ($item === null || $item['tag'] !== $original['tag'] || $item['parentId'] !== $parent)
			{
				return false;
			}
		}
		return true;
	}

	private function plan(
		string $source,
		array $descriptor,
		?string $href,
		array $elements,
		?array $range,
	): ?array
	{
		if (!$this->descriptorValid($descriptor) || str_starts_with($descriptor['kind'], 'undo')
			|| (!in_array($descriptor['kind'], self::UNLINK_KINDS, true) && !$this->hrefSafe($href, $descriptor['target'])))
		{
			return null;
		}
		$element = $this->sourceElement($elements, $descriptor['sourceId']);
		if ($element === null || !$this->isStatic($element))
		{
			return null;
		}
		$edits = [];
		$target = null;
		if ($descriptor['target'] !== null)
		{
			$claim = $descriptor['target'];
			$target = $elements[$claim['id']] ?? null;
			$fragment = $claim['fragment'];
			if ($target === null || $target['inTemplate'] || $target['implied']
				|| in_array($target['tag'], self::FORBIDDEN_TARGETS, true)
				|| $fragment === '' || preg_match('/[\x00-\x20\x7f]/', $fragment)
				|| preg_match('/^__ve|^data-ve/i', $fragment))
			{
				return null;
			}
			$matches = count(array_filter($elements, fn(array $item): bool => $this->value($item, 'id') === $fragment));
			if ($claim['created'])
			{
				if ($this->hasAttribute($target, 'id') || $matches > 0
					|| preg_match('/^ve-target-[A-Za-z\d_.:-]+$/D', $fragment) !== 1)
				{
					return null;
				}
				$insertAt = $target['selfClosing'] ? $target['openEnd'] - 2 : $target['openEnd'] - 1;
				$edits[] = [$insertAt, $insertAt, ' id="' . $fragment . '"'];
			}
			elseif ($this->value($target, 'id') !== $fragment || $matches !== 1)
			{
				return null;
			}
		}
		$owner = null;
		if ($descriptor['kind'] === 'retarget')
		{
			if ($element['tag'] !== 'a' || !$this->restorableHref($this->value($element, 'href')))
			{
				return null;
			}
		}
		elseif ($descriptor['kind'] === self::ACTIVATE_ANCHOR)
		{
			if ($element['tag'] !== 'a' || $this->ctaAttributes($source, $element, false, true) === null
				|| !$this->ctaSourceSafe($source, $elements, $element, true, true))
			{
				return null;
			}
		}
		elseif (in_array($descriptor['kind'], self::UNLINK_KINDS, true))
		{
			$replacement = $this->unlinkReplacement($source, $elements, $element,
				$descriptor['kind'] === self::SOURCE_UNLINK);
			$owner = $this->sourceElement($elements, $element['parentId'] ?? 0);
			if ($replacement === null || $owner === null)
			{
				return null;
			}
			if ($descriptor['kind'] === self::CTA_UNLINK)
			{
				if (!str_starts_with($replacement, '<span ')
					|| (!$this->hasAttribute($element, 'class') && !$this->hasAttribute($element, 'style'))
					|| !$this->ctaSourceSafe($source, $elements, $element, true))
				{
					return null;
				}
				$length = $element['closeStart'] - $element['openEnd'];
				$insert = strlen($replacement) - $length - strlen('</span>') - 1;
				$replacement = substr_replace($replacement, ' ' . self::CTA_MARKER . '="1"', $insert, 0);
			}
			$edits[] = [$element['openStart'], $element['end'], $replacement];
		}
		elseif ($descriptor['kind'] === self::CTA_RELINK)
		{
			$attributes = $this->ctaAttributes($source, $element, true);
			$marked = $this->value($element, self::CTA_MARKER) === '1';
			if ($element['tag'] !== 'span' || $attributes === null
				|| !$this->ctaSourceSafe($source, $elements, $element, $marked))
			{
				return null;
			}
			$owner = $this->sourceElement($elements, $element['parentId'] ?? 0);
			if ($target !== null && $target['id'] === $element['id'] && $descriptor['target']['created'])
			{
				array_pop($edits);
				$attributes[] = 'id="' . $descriptor['target']['fragment'] . '"';
			}
			$attributes[] = 'href="' . $this->escape($href) . '"';
			$edits[] = [$element['openStart'], $element['openEnd'], '<a ' . implode(' ', $attributes) . '>'];
			$edits[] = [$element['closeStart'], $element['end'], '</a>'];
		}
		elseif ($descriptor['kind'] === 'button')
		{
			if ($element['tag'] !== 'button' || !$this->isStatic($element, true))
			{
				return null;
			}
			foreach ($elements as $item)
			{
				if (($item['tag'] === 'form' && $this->descends($elements, $element, $item))
					|| ($item['id'] !== $element['id'] && $this->descends($elements, $item, $element)
						&& !in_array($item['tag'], self::INLINE, true)))
				{
					return null;
				}
			}
			$owner = $this->sourceElement($elements, $element['parentId'] ?? 0);
			if ($owner === null)
			{
				return null;
			}
			$edits[] = [$element['openStart'] + 1, $element['openStart'] + 7, 'a'];
			$edits[] = [$element['closeStart'] + 2, $element['end'] - 1, 'a'];
			foreach ($element['attributes'] as $attribute)
			{
				if ($attribute['name'] === 'type')
				{
					$edits[] = [$attribute['start'], $attribute['end'], ''];
					break;
				}
			}
			$edits[] = [$element['openEnd'] - 1, $element['openEnd'] - 1, ' href="' . $this->escape($href) . '"'];
		}
		else
		{
			$owner = $element;
			if (in_array($element['tag'], ['a', 'button'], true) || $range === null)
			{
				return null;
			}
			foreach ($elements as $item)
			{
				if ($item['tag'] === 'a' && $item['openStart'] < $range[1] && $item['end'] > $range[0])
				{
					return null;
				}
			}
			$edits[] = [$range[1], $range[1], '</a>'];
			$edits[] = [$range[0], $range[0], '<a href="' . $this->escape($href) . '">'];
		}
		if ($owner !== null)
		{
			$changed = $this->splice($source, array_values(array_filter($edits, static fn(array $edit): bool =>
				$edit[0] >= $owner['openEnd'] && $edit[1] <= $owner['closeStart'])));
			$parsed = $this->parser->parse($changed)[$owner['id']] ?? null;
			if ($parsed === null || $parsed['tag'] !== $owner['tag'])
			{
				return null;
			}
			$ops = [['type' => 'setInnerHTML', 'id' => $owner['id'],
				'html' => substr($changed, $parsed['openEnd'], $parsed['closeStart'] - $parsed['openEnd'])]];
		}
		else
		{
			$ops = [['type' => 'setAttr', 'id' => $element['id'], 'name' => 'href', 'value' => $href]];
		}
		if ($target !== null && $descriptor['target']['created']
			&& ($owner === null || !$this->descends($elements, $target, $owner) || $target['id'] === $owner['id']))
		{
			$ops[] = ['type' => 'setAttr', 'id' => $target['id'], 'name' => 'id', 'value' => $descriptor['target']['fragment']];
		}
		$result = $this->apply($source, $ops, $elements);
		if ($result !== null && $descriptor['kind'] === self::SOURCE_UNLINK)
		{
			$after = $result['elements'];
			$keepsAnchor = array_filter($element['attributes'], fn(array $attribute): bool =>
				$this->preservesAttribute($attribute['name'], true));
			$valid = $keepsAnchor
				? $this->sameCtaStructure($elements, $after, $element['id'], 'a')
				: $this->sameUnwrappedStructure($elements, $after, $element);
			if (!$valid)
			{
				return null;
			}
		}
		if ($result !== null && in_array($descriptor['kind'], [self::CTA_UNLINK, self::CTA_RELINK], true)
			&& !$this->sameCtaStructure($elements, $result['elements'], $element['id'],
				$descriptor['kind'] === self::CTA_RELINK ? 'a' : 'span'))
		{
			return null;
		}
		if ($result === null)
		{
			return null;
		}
		$targetId = null;
		if ($descriptor['target'] !== null)
		{
			foreach ($result['elements'] as $item)
			{
				if ($this->value($item, 'id') === $descriptor['target']['fragment'])
				{
					$targetId = $item['id'];
					break;
				}
			}
		}
		return ['ops' => $ops, 'html' => $result['html'], 'inverse' => $result['inverse'], 'targetId' => $targetId];
	}

	// Text ranges count decoded UTF-16 units; source splices use byte offsets.
	private function range(string $source, array $elements, array $owner, array $range): ?array
	{
		$offset = $owner['openEnd'];
		$limit = $owner['closeStart'];
		$markup = [];
		foreach ($elements as $element)
		{
			if ($element['openStart'] < $offset || $element['openStart'] >= $limit)
			{
				continue;
			}
			$tag = $element['tag'];
			if (in_array($tag, HtmlSourceParser::RAW_TEXT_TAGS, true))
			{
				$markup[] = [$element['openStart'], $element['end'], $tag, false];
				continue;
			}
			$markup[] = [$element['openStart'], $element['openEnd'], $tag, false];
			if (!$element['implied'] && $element['end'] > $element['closeStart'])
			{
				$markup[] = [$element['closeStart'], $element['end'], $tag, true];
			}
		}
		usort($markup, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
		$boundaries = ['first' => null, 'last' => null, 'previous' => $offset, 'next' => null];
		$length = 0;
		$comments = [];
		foreach ($markup as [$start, $end, $tag, $close])
		{
			if ($start < $offset || $end > $limit
				|| !$this->appendRangeGap($source, $offset, $start, $range, $boundaries, $length, $comments))
			{
				return null;
			}
			if ($tag === 'br' && !$close)
			{
				$this->recordRangeUnit($start, $end, 1, $range, $boundaries, $length);
			}
			$offset = $end;
		}
		if (!$this->appendRangeGap($source, $offset, $limit, $range, $boundaries, $length, $comments))
		{
			return null;
		}
		if ($boundaries['first'] === null || $boundaries['last'] === null)
		{
			return null;
		}
		$markup = array_merge($markup, $comments);
		foreach ([$boundaries['first'], $boundaries['previous']] as $start)
		{
			foreach ([$boundaries['last'], $boundaries['next'] ?? $limit] as $end)
			{
				$stack = [];
				$valid = true;
				foreach ($markup as [$tagStart, $tagEnd, $tag, $close])
				{
					if ($tagEnd <= $start || $tagStart >= $end)
					{
						continue;
					}
					if (!in_array($tag, self::INLINE, true) || $tagStart < $start || $tagEnd > $end)
					{
						$valid = false;
						break;
					}
					if ($tag === 'br')
					{
						continue;
					}
					if ($close)
					{
						if (array_pop($stack) !== $tag)
						{
							$valid = false;
							break;
						}
					}
					else
					{
						$stack[] = $tag;
					}
				}
				if ($valid && $stack === [])
				{
					return [$start, $end];
				}
			}
		}
		return null;
	}

	private function appendRangeGap(
		string $source,
		int $start,
		int $end,
		array $range,
		array &$boundaries,
		int &$length,
		array &$comments,
	): bool
	{
		$gap = substr($source, $start, $end - $start);
		preg_match_all('~<!--[\s\S]*?-->|<[!?/a-z]~i', $gap, $matches, PREG_OFFSET_CAPTURE);
		$origin = $start;
		foreach ($matches[0] as [$token, $relative])
		{
			if (!str_starts_with($token, '<!--'))
			{
				return false;
			}
			$at = $origin + $relative;
			$this->appendTextUnits(substr($source, $start, $at - $start), $start, $range, $boundaries, $length);
			$start = $at + strlen($token);
			$comments[] = [$at, $start, '', false];
		}
		$this->appendTextUnits(substr($source, $start, $end - $start), $start, $range, $boundaries, $length);

		return true;
	}

	private function appendTextUnits(string $text, int $offset, array $range, array &$boundaries, int &$length): void
	{
		$byteLength = strlen($text);
		$next = $end = 0;
		while ($next < $byteLength)
		{
			$chunkEnd = $next + self::TEXT_SCAN_BYTES;
			// Include enough lookahead to finish a four-byte character started before the chunk boundary.
			$chunk = substr($text, $next, self::TEXT_SCAN_BYTES + 3);
			foreach (mb_str_split($chunk, 1, 'UTF-8') as $character)
			{
				if ($next >= $chunkEnd)
				{
					break;
				}
				$start = $next;
				$size = strlen($character);
				$next += $size;
				if ($start < $end)
				{
					continue;
				}
				$reference = $character === '&' ? HtmlSourceParser::textReferenceAt($text, $start) : null;
				if ($reference !== null)
				{
					[$size, $character] = $reference;
				}
				elseif ($character === "\r" && ($text[$next] ?? '') === "\n")
				{
					$size++;
				}
				$width = intdiv(strlen(mb_convert_encoding($character, 'UTF-16LE', 'UTF-8')), 2);
				$end = $start + $size;
				$this->recordRangeUnit($offset + $start, $offset + $end, $width, $range, $boundaries, $length);
			}
		}
	}

	private function recordRangeUnit(
		int $start,
		int $end,
		int $width,
		array $range,
		array &$boundaries,
		int &$length,
	): void
	{
		if ($length === $range['start'])
		{
			$boundaries['first'] = $start;
		}
		if ($boundaries['next'] === null && $length >= $range['end'])
		{
			$boundaries['next'] = $start;
		}
		$length += $width;
		if ($length === $range['end'])
		{
			$boundaries['last'] = $end;
		}
		if ($length <= $range['start'])
		{
			$boundaries['previous'] = $end;
		}
	}

	private function escape(string $value, string $quote = '"'): string
	{
		return str_replace(['&', "\r", $quote], ['&amp;', '&#13;', $quote === "'" ? '&#39;' : '&quot;'], $value);
	}

	private function splice(string $source, array $edits): string
	{
		usort($edits, static fn(array $left, array $right): int =>
			($right[0] <=> $left[0]) ?: ($right[1] <=> $left[1]));
		foreach ($edits as [$start, $end, $text])
		{
			$source = substr($source, 0, $start) . $text . substr($source, $end);
		}
		return $source;
	}

	private function apply(string $source, array $operations, array $elements): ?array
	{
		if (!array_is_list($operations) || $operations === [])
		{
			return null;
		}
		foreach ($operations as $operation)
		{
			if (!is_array($operation) || !is_int($operation['id'] ?? null))
			{
				return null;
			}
			$type = $operation['type'] ?? null;
			if ($type === 'setInnerHTML' && $this->keys($operation, ['type', 'id', 'html'])
				&& is_string($operation['html'] ?? null))
			{
				continue;
			}
			if ($type !== 'setAttr' || !$this->keys($operation, ['type', 'id', 'name', 'value'])
				|| !in_array($operation['name'] ?? null, ['href', 'id'], true)
				|| !array_key_exists('value', $operation)
				|| ($operation['value'] !== null && !is_string($operation['value'])))
			{
				return null;
			}
			if ($operation['value'] === null && count(array_filter(
				$elements[$operation['id']]['attributes'] ?? [],
				static fn(array $attribute): bool => $attribute['name'] === $operation['name'],
			)) > 1)
			{
				return null;
			}
		}
		$result = (new ChangeSetApplier())->applyOperations($source, $elements, $operations);
		if ($result['skipped'] !== [])
		{
			return null;
		}
		$html = $result['html'];
		$edits = array_reverse($result['edits']);
		// Structural edits renumber IDs, so inverse operations match elements by source offset.
		$after = $this->parser->parse($html);
		$inverse = [];
		foreach ($edits as $edit)
		{
			$operation = $edit['op'];
			$element = $elements[$operation['id']];
			$offset = $element['openStart'];
			foreach ($edits as $other)
			{
				if ($other['end'] <= $element['openStart'])
				{
					$offset += strlen($other['text']) - ($other['end'] - $other['start']);
				}
			}
			$matched = null;
			foreach ($after as $item)
			{
				if ($item['openStart'] === $offset)
				{
					$matched = $item;
					break;
				}
			}
			if ($matched === null)
			{
				return null;
			}
			if ($operation['type'] === 'setInnerHTML')
			{
				$at = $edit['start'];
				foreach ($edits as $other)
				{
					if ($other !== $edit && $other['end'] <= $edit['start'])
					{
						$at += strlen($other['text']) - ($other['end'] - $other['start']);
					}
				}
				if ($matched['openEnd'] !== $at || $matched['closeStart'] !== $at + strlen($edit['text']))
				{
					return null;
				}
				$inverse[] = ['type' => 'setInnerHTML', 'id' => $matched['id'],
					'html' => substr($source, $element['openEnd'], $element['closeStart'] - $element['openEnd'])];
			}
			else
			{
				$before = $this->value($element, $operation['name']);
				$raw = null;
				foreach ($element['attributes'] as $attribute)
				{
					if ($attribute['name'] === $operation['name'])
					{
						$raw = $attribute['rawValue'];
						break;
					}
				}
				$encodedBrackets = $raw !== null && $before !== null
					&& substr_count($raw, '<') + substr_count($raw, '>')
						!== substr_count($before, '<') + substr_count($before, '>');
				if ($this->hasAttribute($element, $operation['name']) && ($before === null || $encodedBrackets))
				{
					return null;
				}
				$inverse[] = ['type' => 'setAttr', 'id' => $matched['id'], 'name' => $operation['name'], 'value' => $before];
			}
		}
		return ['html' => $html, 'inverse' => $inverse, 'elements' => $after];
	}

	private function invalid(): Result
	{
		Loc::loadMessages(__DIR__ . '/ChangeSetApplier.php');

		return (new Result())->addError(new Error(
			Loc::getMessage('VISUALEDITOR_CHANGESET_REJECTED'),
			'write-rejected',
		));
	}
}
