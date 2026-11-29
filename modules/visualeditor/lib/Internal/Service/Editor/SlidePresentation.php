<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

final class SlidePresentation
{
	private const SPACE = '[' . HtmlSourceParser::ECMASCRIPT_WHITESPACE . ']';
	private const TAB_ROLES = ['tablist', 'tab', 'tabpanel'];
	private const WIDGET_CLASS = '/^(?:carousel|slider|swiper|slick|splide|glide|owl|embla|flickity'
		. '|gallery|tabs|accordion|lightbox|modal)(?:$|[-_])/';
	private const PROFILE_SELECTORS = [
		'.stage', '.deck', '.slide', '.slide.is-current', '.slide.active', '.slide.prev', '.slide.is-active',
	];

	private array $attributes = [];
	private array $classes = [];
	private ?array $groupSlides = null;

	public function __construct(
		private readonly string $html,
		private readonly array $elements,
	)
	{
	}

	public function canBeRoot(array $element): bool
	{
		if ($element['inTemplate'])
		{
			return false;
		}
		if ($this->isCandidate($element))
		{
			return true;
		}

		$slides = $this->getGroupSlides();

		return count($slides) >= 3 && $slides[0]['parentId'] === $element['id'];
	}

	public function getModel(): ?array
	{
		$candidates = [];
		foreach ($this->elements as $element)
		{
			if (!$element['inTemplate'] && $this->isCandidate($element))
			{
				$candidates[] = $element;
			}
		}
		if (count($candidates) > 1)
		{
			return null;
		}
		if ($candidates === [])
		{
			return $this->getSourceGroup();
		}

		[$root] = $candidates;
		if ($this->hasWidgetAncestor($root, '/^(?:gallery|carousel|tabs|accordion)(?:$|[-_])/'))
		{
			return null;
		}
		$declared = $this->hasAttribute($root, 'data-presentation');
		$slides = [];
		foreach ($this->elements as $element)
		{
			if ($element['inTemplate'] || $element['parentId'] !== $root['id'])
			{
				continue;
			}
			if ($declared ? $this->hasAttribute($element, 'data-slide') : $this->isNamedSlide($element, 'section'))
			{
				$slides[] = $element;
			}
		}
		if ($slides === [])
		{
			return $declared ? null : $this->getSourceGroup($root);
		}
		$family = $declared ? $this->getDeclaredFamily($root, $slides) : $this->getNativeFamily($root, $slides);
		if ($family === null)
		{
			return $declared ? null : $this->getSourceGroup($root);
		}

		return ['root' => $root, 'slides' => $slides, 'family' => $family, 'group' => false];
	}

	public function isNamedSlide(array $element, string $tag): bool
	{
		return $element['tag'] === $tag && $this->hasClass($element, 'slide');
	}

	public function hasAttribute(array $element, string $name): bool
	{
		return array_key_exists($name, $this->getAttributes($element));
	}

	public static function splitClasses(string $class): array
	{
		return preg_split('/' . self::SPACE . '+/u', $class) ?: [];
	}

	private function getAttributes(array $element): array
	{
		$id = $element['id'];
		if (!isset($this->attributes[$id]))
		{
			$attributes = [];
			foreach ($element['attributes'] as $attribute)
			{
				$name = $attribute['name'];
				if (!array_key_exists($name, $attributes))
				{
					$attributes[$name] = HtmlSourceParser::attributeValue($attribute);
				}
			}
			$this->attributes[$id] = $attributes;
		}

		return $this->attributes[$id];
	}

	private function getClasses(array $element): array
	{
		return $this->classes[$element['id']] ??= self::splitClasses($this->getValue($element, 'class'));
	}

	private function getValue(array $element, string $name): string
	{
		return $this->getAttributes($element)[$name] ?? '';
	}

	private function hasClass(array $element, string $class): bool
	{
		return in_array($class, $this->getClasses($element), true);
	}

	private function isCandidate(array $element): bool
	{
		$id = $this->getValue($element, 'id');

		return $this->hasAttribute($element, 'data-presentation')
			|| ($element['tag'] === 'main' && $id === 'stage' && $this->hasClass($element, 'stage'))
			|| ($id === 'deck' && $this->hasClass($element, 'deck'))
			|| $this->isSequentialDeck($element)
		;
	}

	private function isSequentialDeck(array $element): bool
	{
		if ($element['tag'] !== 'div' || $this->hasAttribute($element, 'id') || !$this->hasClass($element, 'deck'))
		{
			return false;
		}
		$stage = $this->elements[$element['parentId']] ?? null;
		$presentation = $stage === null ? null : ($this->elements[$stage['parentId']] ?? null);

		return $stage !== null && $stage['tag'] === 'div' && $this->hasClass($stage, 'stage')
			&& $presentation !== null && $presentation['tag'] === 'main' && $this->hasClass($presentation, 'presentation');
	}

	private function hasWidgetAncestor(array $root, string $pattern): bool
	{
		for ($element = $root; $element !== null; $element = $this->elements[$element['parentId']] ?? null)
		{
			if ($this->isWidget($element, $pattern))
			{
				return true;
			}
		}

		return false;
	}

	private function isWidget(array $element, string $pattern = self::WIDGET_CLASS): bool
	{
		return in_array($this->getValue($element, 'role'), self::TAB_ROLES, true)
			|| preg_grep($pattern, $this->getClasses($element)) !== [];
	}

	private function getGroupSlides(): array
	{
		if ($this->groupSlides !== null)
		{
			return $this->groupSlides;
		}

		$this->groupSlides = [];
		foreach ($this->elements as $element)
		{
			if ($element['inTemplate'])
			{
				continue;
			}
			foreach ($element['attributes'] as $attribute)
			{
				if ($attribute['name'] !== 'class')
				{
					continue;
				}
				$classes = self::splitClasses(HtmlSourceParser::attributeValue($attribute) ?? '');
				if (in_array('slide', $classes, true))
				{
					$this->groupSlides[] = $element;
				}
				break;
			}
		}

		return $this->groupSlides;
	}

	private function getSourceGroup(?array $rejectedCandidate = null): ?array
	{
		$slides = $this->getGroupSlides();
		if (count($slides) < 3)
		{
			return null;
		}
		$root = $this->elements[$slides[0]['parentId']] ?? null;
		if (
			$root === null || $root['implied'] || $root['selfClosing']
			|| in_array($root['tag'], ['html', 'head', 'body'], true)
			|| $this->hasWidgetAncestor($root, self::WIDGET_CLASS)
			|| ($rejectedCandidate !== null && (
				$this->isAncestor($root, $rejectedCandidate) || $this->isAncestor($rejectedCandidate, $root)
			))
		)
		{
			return null;
		}
		foreach ($slides as $slide)
		{
			if (
				$slide['parentId'] !== $root['id'] || $slide['tag'] !== $slides[0]['tag']
				|| $slide['implied'] || $this->isWidget($slide)
			)
			{
				return null;
			}
		}

		return ['root' => $root, 'slides' => $slides, 'family' => 'generic', 'group' => true];
	}

	private function isAncestor(array $ancestor, array $element): bool
	{
		for ($current = $element; $current !== null; $current = $this->elements[$current['parentId']] ?? null)
		{
			if ($current['id'] === $ancestor['id'])
			{
				return true;
			}
		}

		return false;
	}

	private function getDeclaredFamily(array $root, array $slides): ?string
	{
		$declared = $this->getValue($root, 'data-presentation');
		if ($declared === 'deck')
		{
			if ($this->hasWidgetAncestor($root, self::WIDGET_CLASS))
			{
				return null;
			}
			foreach ($slides as $slide)
			{
				if ($this->isWidget($slide))
				{
					return null;
				}
			}

			return 'generic';
		}

		return $declared === 'stack' && $this->isStaticStack($slides) ? 'stack' : 'flow';
	}

	private function isStaticStack(array $slides): bool
	{
		$visible = 0;
		foreach ($slides as $slide)
		{
			if (preg_match(
				'/display' . self::SPACE . '*:' . self::SPACE . '*none|visibility' . self::SPACE . '*:' . self::SPACE
					. '*hidden|opacity' . self::SPACE . '*:' . self::SPACE . '*0(?:' . self::SPACE . '|;|\z)/u',
				strtolower($this->getValue($slide, 'style')),
			))
			{
				return false;
			}
			if (!$this->hasAttribute($slide, 'hidden'))
			{
				if ($this->getValue($slide, 'aria-hidden') === 'true' || ++$visible > 1)
				{
					return false;
				}
			}
		}
		if ($visible !== 1)
		{
			return false;
		}
		foreach ($this->elements as $element)
		{
			if ($element['inTemplate'])
			{
				continue;
			}
			if (
				($element['tag'] === 'template' && $this->hasAttribute($element, 'shadowrootmode'))
				|| ($element['tag'] === 'script' && !in_array(
					strtolower(HtmlSourceParser::trimScriptWhitespace($this->getValue($element, 'type'))),
					['application/json', 'application/ld+json'],
					true,
				))
				|| preg_grep('/^on/i', array_keys($this->getAttributes($element))) !== []
			)
			{
				return false;
			}
		}

		return true;
	}

	private function getNativeFamily(array $root, array $slides): ?string
	{
		if (count($slides) < 2 || !$this->hasNativeSlides($root, $slides))
		{
			return null;
		}
		$rules = $this->getProfileRules();
		$matchesStage = $this->matchesProfile($rules, '.stage', ['position' => 'relative', 'overflow' => 'hidden'])
			&& ($rules['.stage']['aspect-ratio'] ?? '') !== '';
		if ($this->getValue($root, 'id') === 'stage')
		{
			$matches = $matchesStage && $this->matchesProfile($rules, '.slide', [
				'position' => 'absolute', 'inset' => '0', 'display' => 'grid', 'opacity' => '0', 'visibility' => 'hidden',
			]) && $this->matchesProfile($rules, '.slide.is-current', ['opacity' => '1', 'visibility' => 'visible']);

			return $matches ? 'deck' : null;
		}
		if (!$this->hasAttribute($root, 'id'))
		{
			$active = array_filter($slides, fn(array $el): bool => $this->hasClass($el, 'is-active'));
			$matches = count($active) === 1 && $this->hasSequentialNavigation($root) && $matchesStage
				&& $this->matchesProfile($rules, '.deck', ['position' => 'absolute', 'inset' => '0'])
				&& $this->matchesProfile($rules, '.slide', [
					'position' => 'absolute', 'inset' => '0', 'display' => 'none', 'opacity' => '0',
				]) && preg_match(
					'/^translatey\(14px\)' . self::SPACE . '+scale\(\.995\)\z/u',
					$rules['.slide']['transform'] ?? '',
				) === 1
				&& $this->matchesProfile($rules, '.slide.is-active', [
					'display' => 'block', 'opacity' => '1', 'transform' => 'none',
				]);

			return $matches ? 'presentation' : null;
		}
		$matches = $this->matchesProfile($rules, '.deck', ['position' => 'fixed', 'inset' => '0'])
			&& $this->matchesProfile($rules, '.slide', [
				'position' => 'absolute', 'inset' => '0', 'display' => 'flex', 'opacity' => '0', 'pointer-events' => 'none',
			]) && $this->matchesProfile($rules, '.slide.active', [
				'opacity' => '1', 'pointer-events' => 'auto', 'transform' => 'none',
			]) && ($rules['.slide.prev']['transform'] ?? '') !== '';

		return $matches ? 'presentation' : null;
	}

	private function hasNativeSlides(array $root, array $slides): bool
	{
		$slideIds = array_fill_keys(array_column($slides, 'id'), true);
		$ancestors = [];
		foreach ($this->elements as $element)
		{
			if ($element['inTemplate'])
			{
				continue;
			}
			$id = $element['id'];
			$isSlide = isset($slideIds[$id]);
			$ancestor = $isSlide || $id === $root['id'] ? $id : ($ancestors[$element['parentId']] ?? null);
			$ancestors[$id] = $ancestor;
			if (
				(!$isSlide && $this->hasClass($element, 'slide'))
				|| (($isSlide || $ancestor === $root['id'])
					&& in_array($this->getValue($element, 'role'), self::TAB_ROLES, true))
			)
			{
				return false;
			}
		}

		return true;
	}

	private function hasSequentialNavigation(array $root): bool
	{
		$navs = [];
		$previous = [];
		$next = [];
		foreach ($this->elements as $element)
		{
			if ($element['inTemplate'])
			{
				continue;
			}
			if ($element['tag'] === 'nav' && $this->hasClass($element, 'presentation-ui'))
			{
				$navs[] = $element;
			}
			if ($this->hasClass($element, 'previous'))
			{
				$previous[] = $element;
			}
			if ($this->hasClass($element, 'next'))
			{
				$next[] = $element;
			}
		}

		return count($navs) === 1 && $navs[0]['parentId'] === $root['parentId']
			&& count($previous) === 1 && count($next) === 1 && $previous[0]['id'] !== $next[0]['id']
			&& $previous[0]['tag'] === 'button' && $next[0]['tag'] === 'button'
			&& $previous[0]['parentId'] === $navs[0]['id'] && $next[0]['parentId'] === $navs[0]['id'];
	}

	private function getProfileRules(): array
	{
		$rules = [];
		foreach ($this->elements as $element)
		{
			if ($element['inTemplate'] || $element['tag'] !== 'style')
			{
				continue;
			}
			$media = strtolower(HtmlSourceParser::trimScriptWhitespace($this->getValue($element, 'media')));
			$type = strtolower(HtmlSourceParser::trimScriptWhitespace($this->getValue($element, 'type')));
			if (!in_array($media, ['', 'all', 'screen'], true) || !in_array($type, ['', 'text/css'], true))
			{
				continue;
			}
			$css = substr($this->html, $element['openEnd'], $element['closeStart'] - $element['openEnd']);
			$css = preg_replace('~/\*.*?\*/|"(?:[^"\\\\]++|\\\\.)*"|\'(?:[^\'\\\\]++|\\\\.)*\'~s', ' ', $css) ?? '';
			$this->collectProfileRules($css, $rules);
		}

		return $rules;
	}

	private function collectProfileRules(string $css, array &$rules): void
	{
		preg_match_all('/[{}]/', $css, $braces, PREG_OFFSET_CAPTURE);
		$depth = 0;
		$cursor = 0;
		$start = 0;
		$selectors = '';
		foreach ($braces[0] as [$brace, $offset])
		{
			if ($brace === '{')
			{
				if ($depth++ === 0)
				{
					$selectors = HtmlSourceParser::trimScriptWhitespace(substr($css, $cursor, $offset - $cursor));
					$start = $offset + 1;
				}

				continue;
			}
			if ($depth === 0 || --$depth !== 0)
			{
				continue;
			}
			$cursor = $offset + 1;
			$body = substr($css, $start, $offset - $start);
			if (str_starts_with($selectors, '@') || str_contains($body, '{'))
			{
				continue;
			}
			$selectors = array_map(HtmlSourceParser::trimScriptWhitespace(...), explode(',', $selectors));
			foreach (array_intersect($selectors, self::PROFILE_SELECTORS) as $selector)
			{
				foreach (explode(';', $body) as $declaration)
				{
					$pair = explode(':', $declaration, 2);
					if (count($pair) === 2)
					{
						[$key, $value] = array_map(
							static fn(string $part): string => mb_strtolower(
								HtmlSourceParser::trimScriptWhitespace($part),
								'UTF-8',
							),
							$pair,
						);
						$previous = $rules[$selector] ?? [];
						$rules[$selector][$key] = array_key_exists($key, $previous) && $previous[$key] !== $value
							? null : $value;
					}
				}
			}
		}
	}

	private function matchesProfile(array $rules, string $selector, array $expected): bool
	{
		return array_intersect_assoc($expected, $rules[$selector] ?? []) === $expected;
	}
}
