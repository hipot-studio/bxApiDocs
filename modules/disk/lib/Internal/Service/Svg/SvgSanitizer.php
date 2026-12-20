<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Svg;

/**
 * Rebuilds an untrusted SVG document out of closed lists of elements and attributes.
 *
 * The document is parsed without the network, everything outside the lists is dropped together with its
 * children, references may point only inside the document, and what comes out is the result of the rebuild,
 * never the bytes that came in. A document that cannot be rebuilt safely gives `null`, and so does a portal
 * without the `dom` extension.
 */
final class SvgSanitizer
{
	private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';
	private const XMLNS_NAMESPACE = 'http://www.w3.org/2000/xmlns/';

	private const ALLOWED_ELEMENTS = [
		'svg',
		'g',
		'defs',
		'symbol',
		'use',
		'title',
		'desc',
		'path',
		'rect',
		'circle',
		'ellipse',
		'line',
		'polyline',
		'polygon',
		'text',
		'tspan',
		'lineargradient',
		'radialgradient',
		'stop',
		'clippath',
		'mask',
		'pattern',
	];

	private const ALLOWED_ATTRIBUTES = [
		'id',
		'class',
		'style',
		'transform',
		'd',
		'x',
		'y',
		'dx',
		'dy',
		'x1',
		'y1',
		'x2',
		'y2',
		'cx',
		'cy',
		'r',
		'rx',
		'ry',
		'fx',
		'fy',
		'fr',
		'width',
		'height',
		'points',
		'offset',
		'viewbox',
		'version',
		'preserveaspectratio',
		'fill',
		'fill-opacity',
		'fill-rule',
		'stroke',
		'stroke-width',
		'stroke-linecap',
		'stroke-linejoin',
		'stroke-dasharray',
		'stroke-dashoffset',
		'stroke-opacity',
		'stroke-miterlimit',
		'opacity',
		'stop-color',
		'stop-opacity',
		'clip-path',
		'clip-rule',
		'clippathunits',
		'mask',
		'maskunits',
		'maskcontentunits',
		'gradientunits',
		'gradienttransform',
		'patternunits',
		'patterncontentunits',
		'patterntransform',
		'spreadmethod',
		'font-family',
		'font-size',
		'font-style',
		'font-weight',
		'text-anchor',
		'dominant-baseline',
		'letter-spacing',
		'display',
		'visibility',
		'overflow',
		'vector-effect',
		'href',
		'xlink:href',
	];

	private const DANGEROUS_STYLE_FRAGMENTS = ['url(', '@import', 'expression'];

	/**
	 * @return string|null The rebuilt document, or `null` when it cannot be rebuilt.
	 */
	public function sanitize(string $bytes): ?string
	{
		if ($bytes === '' || !class_exists(\DOMDocument::class) || self::declaresDoctypeOrEntity($bytes))
		{
			return null;
		}

		$document = new \DOMDocument();
		$previousErrors = libxml_use_internal_errors(true);
		try
		{
			$loaded = $document->loadXML($bytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		}
		catch (\Throwable)
		{
			$loaded = false;
		}
		finally
		{
			libxml_clear_errors();
			libxml_use_internal_errors($previousErrors);
		}

		$root = $document->documentElement;
		if (
			!$loaded
			|| $document->doctype !== null
			|| !$root instanceof \DOMElement
			|| strtolower($root->localName) !== 'svg'
		)
		{
			return null;
		}

		self::keepRootAlone($document, $root);
		self::sanitizeElement($root);

		$rebuilt = $document->saveXML();

		return is_string($rebuilt) && $rebuilt !== '' ? $rebuilt : null;
	}

	/**
	 * A fast refusal for the usual single-byte encodings; the parsed document is what decides for the
	 * rest, so an encoding this scan cannot read changes nothing.
	 */
	private static function declaresDoctypeOrEntity(string $bytes): bool
	{
		return stripos($bytes, '<!DOCTYPE') !== false || stripos($bytes, '<!ENTITY') !== false;
	}

	/**
	 * The rebuild owns the whole document, not just the drawing: a processing instruction or a comment
	 * sitting beside the root element is not carried into what gets stored.
	 */
	private static function keepRootAlone(\DOMDocument $document, \DOMElement $root): void
	{
		foreach (iterator_to_array($document->childNodes) as $node)
		{
			if ($node !== $root)
			{
				$document->removeChild($node);
			}
		}
	}

	/**
	 * Everything outside the lists goes away with its children: a dropped element is not unwrapped,
	 * so nothing it carried can survive it. Text stays, comments and processing instructions do not.
	 */
	private static function sanitizeElement(\DOMElement $element): void
	{
		foreach (iterator_to_array($element->childNodes) as $child)
		{
			if ($child instanceof \DOMElement)
			{
				if (self::isAllowedElement($child))
				{
					self::sanitizeElement($child);
				}
				else
				{
					$element->removeChild($child);
				}

				continue;
			}

			if (!$child instanceof \DOMText && !$child instanceof \DOMCdataSection)
			{
				$element->removeChild($child);
			}
		}

		self::sanitizeAttributes($element);
	}

	private static function isAllowedElement(\DOMElement $element): bool
	{
		$namespace = $element->namespaceURI;
		if ($namespace !== null && $namespace !== self::SVG_NAMESPACE)
		{
			return false;
		}

		return in_array(strtolower($element->localName), self::ALLOWED_ELEMENTS, true);
	}

	private static function sanitizeAttributes(\DOMElement $element): void
	{
		foreach (iterator_to_array($element->attributes ?? []) as $attribute)
		{
			if (!$attribute instanceof \DOMAttr || self::isNamespaceDeclaration($attribute))
			{
				continue;
			}

			$name = strtolower($attribute->nodeName);
			$value = $attribute->value;
			$drop = str_starts_with($name, 'on')
				|| !in_array($name, self::ALLOWED_ATTRIBUTES, true)
				|| (self::isReference($name) && !str_starts_with(trim($value), '#'))
				|| ($name === 'style' && self::isDangerousStyle($value))
				|| self::refersOutside($value)
			;

			if ($drop)
			{
				$element->removeAttributeNode($attribute);
			}
		}
	}

	private static function isNamespaceDeclaration(\DOMAttr $attribute): bool
	{
		return $attribute->namespaceURI === self::XMLNS_NAMESPACE
			|| $attribute->nodeName === 'xmlns'
			|| str_starts_with($attribute->nodeName, 'xmlns:')
		;
	}

	private static function isReference(string $name): bool
	{
		return $name === 'href' || $name === 'xlink:href';
	}

	/**
	 * Presentation attributes and `style` are read as CSS, where `url(` may name any address and an escape
	 * such as `\75 rl(` spells it past a plain text check. A reference may point only inside the document,
	 * and a value with an escape is not kept at all.
	 */
	private static function refersOutside(string $value): bool
	{
		return str_contains($value, '\\')
			|| preg_match('/url\s*\(\s*+(?![\'"]?\s*#)/i', $value) === 1
		;
	}

	private static function isDangerousStyle(string $value): bool
	{
		foreach (self::DANGEROUS_STYLE_FRAGMENTS as $fragment)
		{
			if (stripos($value, $fragment) !== false)
			{
				return true;
			}
		}

		return false;
	}
}
