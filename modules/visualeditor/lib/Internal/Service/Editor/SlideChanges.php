<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

final class SlideChanges
{
	private const WHITESPACE = '/^[\x09\x0a\x0c\x0d ]*\z/';

	private readonly ?array $model;
	private ?SlidePresentation $presentation;
	private ?array $existingSlides = null;
	private array $decisions = [];

	public function __construct(
		private readonly string $source,
		private readonly array $elements,
		private readonly \Closure $parse,
	)
	{
		$this->presentation = new SlidePresentation($source, $elements);
	}

	public function check(
		array $operation,
		\Closure $hasUnchangedMarkup,
		\Closure $validateSlide,
	): ?bool
	{
		if ($this->presentation !== null)
		{
			$id = $operation['id'];
			$target = is_int($id) ? ($this->elements[$id] ?? null) : null;
			if ($target === null || !$this->presentation->canBeRoot($target))
			{
				return null;
			}

			$this->model = $this->presentation->getModel();
			$this->presentation = null;
		}

		if ($this->model === null || $operation['id'] !== $this->model['root']['id'])
		{
			return null;
		}

		$html = $operation['html'];
		if (!array_key_exists($html, $this->decisions))
		{
			$this->decisions[$html] = $this->checkRoot($html, $hasUnchangedMarkup, $validateSlide);
		}

		return $this->decisions[$html];
	}

	private function checkRoot(string $html, \Closure $hasUnchangedMarkup, \Closure $validateSlide): ?bool
	{
		$root = $this->model['root'];
		$slides = $this->model['slides'];
		$reorder = !$this->model['group'] && count($slides) >= 2;
		$fragment = $this->parseCandidate($html, $root);
		if ($fragment === null)
		{
			return $reorder ? false : null;
		}
		$delta = count($fragment['spliceSlides']) - count($slides);
		if (abs($delta) === 1)
		{
			$splice = array_replace($fragment, ['slides' => $fragment['spliceSlides']]);
			$result = $this->checkSplice($html, $root, $slides, $splice, $delta > 0, $validateSlide);
			if ($result !== null)
			{
				return $result;
			}
		}
		if (!$reorder)
		{
			return null;
		}
		if (count($fragment['slides']) !== count($slides))
		{
			return false;
		}

		return $this->checkReorder($fragment, $hasUnchangedMarkup);
	}

	private function parseCandidate(string $html, array $root): ?array
	{
		if ($root['implied'] || $root['selfClosing'] || $root['closeStart'] < $root['openEnd'])
		{
			return null;
		}
		$source = substr($this->source, $root['openStart'], $root['openEnd'] - $root['openStart']) . $html
			. substr($this->source, $root['closeStart'], $root['end'] - $root['closeStart']);
		$elements = ($this->parse)($source);
		$innerRoot = reset($elements);
		if (
			!is_array($innerRoot) || $innerRoot['openStart'] !== 0 || $innerRoot['parentId'] !== null
			|| $innerRoot['tag'] !== $root['tag'] || $innerRoot['end'] !== strlen($source)
		)
		{
			return null;
		}
		$slides = [];
		$spliceSlides = [];
		$presentation = new SlidePresentation($source, $elements);
		$declared = $presentation->hasAttribute($innerRoot, 'data-presentation');
		$tag = $this->model['group'] ? $this->model['slides'][0]['tag'] : 'section';
		foreach ($elements as $element)
		{
			if ($element['parentId'] !== $innerRoot['id'])
			{
				continue;
			}
			if ($declared)
			{
				if ($presentation->hasAttribute($element, 'data-slide'))
				{
					$slides[] = $element;
					$spliceSlides[] = $element;
				}
				continue;
			}
			if ($presentation->isNamedSlide($element, 'section'))
			{
				$slides[] = $element;
			}
			if ($element['tag'] === $tag)
			{
				foreach ($element['attributes'] as $attribute)
				{
					if ($attribute['name'] !== 'class')
					{
						continue;
					}
					$classes = SlidePresentation::splitClasses(HtmlSourceParser::attributeValue($attribute) ?? '');
					if (in_array('slide', $classes, true))
					{
						$spliceSlides[] = $element;
						break;
					}
				}
			}
		}

		return [
			'source' => $source,
			'root' => $innerRoot,
			'slides' => $slides,
			'spliceSlides' => $spliceSlides,
			'elements' => $elements,
		];
	}

	private function checkSplice(
		string $html,
		array $root,
		array $slides,
		array $fragment,
		bool $inserting,
		\Closure $validateSlide,
	): ?bool
	{
		if (
			$this->getRanges($this->source, $root, $slides, $this->elements, false) === null
			|| $this->getRanges($fragment['source'], $fragment['root'], $fragment['slides'], $fragment['elements'], false)
				=== null
		)
		{
			return null;
		}
		$inner = substr($this->source, $root['openEnd'], $root['closeStart'] - $root['openEnd']);
		$original = ['source' => $this->source, 'root' => $root, 'slides' => $slides];
		$slide = $inserting ? $this->findRemovedSlide($fragment, $inner) : $this->findRemovedSlide($original, $html);
		if ($slide === null)
		{
			return null;
		}
		$next = substr($this->source, 0, $root['openEnd']) . $html . substr($this->source, $root['closeStart']);
		$nextElements = ($this->parse)($next);
		$model = (new SlidePresentation($next, $nextElements))->getModel();
		if (
			$model === null || $model['root']['id'] !== $root['id'] || $model['family'] !== $this->model['family']
			|| $model['group'] !== $this->model['group']
			|| $this->getRanges($next, $model['root'], $model['slides'], $nextElements, false) === null
		)
		{
			return null;
		}
		if ($inserting)
		{
			$this->existingSlides ??= $this->getCopyVariants($this->source, $slides, $this->elements);
			$isCopy = isset($this->existingSlides[$slide]);
		}
		else
		{
			$isCopy = isset($this->getCopyVariants($next, $model['slides'], $nextElements)[$slide]);
		}

		return $validateSlide($slide, $isCopy);
	}

	private function findRemovedSlide(array $layout, string $smaller): ?string
	{
		$source = $layout['source'];
		$innerStart = $layout['root']['openEnd'];
		$innerEnd = $layout['root']['closeStart'];
		$length = $innerEnd - $innerStart - strlen($smaller);
		foreach ($layout['slides'] as $element)
		{
			$start = $element['end'] - $length;
			if ($start < $innerStart || $start > $element['openStart'])
			{
				continue;
			}
			$indent = substr($source, $start, $element['openStart'] - $start);
			if (preg_match(self::WHITESPACE, $indent) !== 1)
			{
				continue;
			}
			$rest = substr($source, $innerStart, $start - $innerStart)
				. substr($source, $element['end'], $innerEnd - $element['end']);
			if ($rest === $smaller)
			{
				return $this->getElementHtml($source, $element);
			}
		}

		return null;
	}

	private function getCopyVariants(string $source, array $slides, array $elements): array
	{
		$taken = [];
		foreach ($elements as $element)
		{
			foreach ($element['attributes'] as $attribute)
			{
				if ($attribute['name'] === 'data-slide-id' && $attribute['rawValue'] !== null)
				{
					$taken[strtolower(HtmlSourceParser::attributeValue($attribute))] = true;
				}
			}
		}
		$copies = [];
		$suffixes = [];
		foreach ($slides as $slide)
		{
			$copies[$this->getElementHtml($source, $slide)] = true;
			$id = array_values(array_filter(
				$slide['attributes'],
				static fn(array $attribute): bool => $attribute['name'] === 'data-slide-id',
			));
			if (count($id) !== 1 || $id[0]['quote'] === '')
			{
				continue;
			}
			$value = HtmlSourceParser::attributeValue($id[0]) ?? '';
			if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*\z/', $value) !== 1)
			{
				continue;
			}
			$base = preg_replace('/-[0-9]+\z/', '', $value);
			$key = strtolower($base);
			$number = $suffixes[$key] ?? 2;
			while (isset($taken[$key . '-' . $number]))
			{
				$number++;
			}
			$suffixes[$key] = $number;
			$copy = substr($source, $slide['openStart'], $id[0]['valueStart'] - $slide['openStart']) . $base . '-' . $number
				. substr($source, $id[0]['valueEnd'], $slide['end'] - $id[0]['valueEnd']);
			$copies[$copy] = true;
		}

		return $copies;
	}

	private function checkReorder(array $fragment, \Closure $hasUnchangedMarkup): bool
	{
		$before = $this->getRanges($this->source, $this->model['root'], $this->model['slides'], $this->elements, true);
		$after = $this->getRanges($fragment['source'], $fragment['root'], $fragment['slides'], $fragment['elements'], true);
		if ($before === null || $after === null || $before['slots'] !== $after['slots'])
		{
			return false;
		}
		$beforeCounts = array_count_values($before['slides']);
		$afterCounts = array_count_values($after['slides']);
		ksort($beforeCounts);
		ksort($afterCounts);
		if ($beforeCounts === $afterCounts && preg_match(self::WHITESPACE, implode('', $before['slots'])) === 1)
		{
			return true;
		}
		foreach ($before['slides'] as $index => $slide)
		{
			if (!$hasUnchangedMarkup($slide, $after['slides'][$index]))
			{
				return false;
			}
		}

		return true;
	}

	private function getRanges(string $source, array $root, array $slides, array $elements, bool $reorder): ?array
	{
		if (
			$root['implied'] || $root['selfClosing'] || $root['closeStart'] < $root['openEnd']
			|| ($reorder && ($root['isVoid'] || !$this->hasCloseTag($source, $root)))
		)
		{
			return null;
		}
		$slots = [];
		$slideHtml = [];
		$cursor = $root['openEnd'];
		$elements = array_values($elements);
		$index = 0;
		foreach ($slides as $slide)
		{
			if (
				$slide['parentId'] !== $root['id'] || $slide['implied'] || $slide['selfClosing']
				|| $slide['openStart'] < $cursor || $slide['end'] > $root['closeStart']
				|| !str_starts_with(substr($source, $slide['closeStart'], 2), '</')
				|| ($reorder && ($slide['isVoid'] || !$this->hasCloseTag($source, $slide)))
			)
			{
				return null;
			}
			while (isset($elements[$index]) && $elements[$index]['openStart'] < $slide['openStart'])
			{
				$index++;
			}
			while (isset($elements[$index]) && $elements[$index]['openStart'] < $slide['end'])
			{
				$element = $elements[$index++];
				if ($element['implied'] || $element['end'] > $slide['end'])
				{
					return null;
				}
			}
			$slots[] = substr($source, $cursor, $slide['openStart'] - $cursor);
			$slideHtml[] = $this->getElementHtml($source, $slide);
			$cursor = $slide['end'];
		}
		$slots[] = substr($source, $cursor, $root['closeStart'] - $cursor);

		return ['slides' => $slideHtml, 'slots' => $slots];
	}

	private function hasCloseTag(string $source, array $element): bool
	{
		$closing = substr($source, $element['closeStart'], $element['end'] - $element['closeStart']);

		return preg_match('~^</' . preg_quote($element['tag'], '~') . '[\x09\x0a\x0c\x0d ]*>\z~i', $closing) === 1;
	}

	private function getElementHtml(string $source, array $element): string
	{
		return substr($source, $element['openStart'], $element['end'] - $element['openStart']);
	}
}
