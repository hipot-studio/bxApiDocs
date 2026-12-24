<?php

declare(strict_types=1);

namespace Bitrix\VisualEditor\Internal\Service\Editor;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilities;
use Bitrix\VisualEditor\Public\Adapter\EditorRefusal;

final class ChangeSetValidator
{
	private const OPERATION_TYPES = ['setInnerHTML', 'setAttr'];
	private const URL_ATTRIBUTES = [
		'href', 'src', 'srcset', 'poster', 'action', 'formaction', 'background', 'cite',
		'data', 'longdesc', 'usemap', 'ping', 'xlink:href', 'codebase', 'profile', 'manifest',
	];
	private const FORBIDDEN_ATTRIBUTES = ['data-ve', 'srcdoc', 'contenteditable'];
	private const SERVER_CODE = '/<\?|<%|<!--#/';
	private const SRCSET_URL = '/^[' . HtmlSourceParser::ECMASCRIPT_WHITESPACE . ']*'
		. '([^' . HtmlSourceParser::ECMASCRIPT_WHITESPACE . ']+)/u';
	private const ALLOWED_TAGS = [
		'a', 'abbr', 'address', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center',
		'cite', 'code', 'data', 'dd', 'del', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure',
		'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'kbd', 'label', 'li',
		'mark', 'nobr', 'ol', 'p', 'picture', 'pre', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small',
		'source', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th',
		'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr',
	];
	private const SLIDE_TAGS = [
		'section', 'article', 'aside', 'header', 'footer', 'nav', 'hgroup', 'canvas', 'video', 'audio', 'track',
		'svg', 'g', 'defs', 'symbol', 'marker', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
		'text', 'tspan', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern',
	];

	public function __construct(private readonly HtmlSourceParser $parser = new HtmlSourceParser())
	{
	}

	public function validateEnvelope(array $changeSet, EditorCapabilities $capabilities): Result
	{
		$schemaVersion = $changeSet['schemaVersion'] ?? null;
		if (
			$schemaVersion !== 1
			|| !is_string($changeSet['baseVersion'] ?? null)
			|| preg_match('/^[0-9a-f]{12}\z/', $changeSet['baseVersion']) !== 1
			|| !is_array($changeSet['ops'] ?? null)
			|| !array_is_list($changeSet['ops'])
			|| count($changeSet['ops']) > $capabilities->maxOps
		)
		{
			return $this->invalid();
		}

		return new Result();
	}

	public function validate(
		array $changeSet,
		?callable $unchangedMarkup = null,
		EditorCapabilities $capabilities = new EditorCapabilities(),
		?callable $slideChanges = null,
		?string $sourceHtml = null,
	): Result
	{
		$envelope = $this->validateEnvelope($changeSet, $capabilities);
		if (!$envelope->isSuccess())
		{
			return $envelope;
		}

		if (array_key_exists('linkEdit', $changeSet))
		{
			return $sourceHtml === null
				? $this->invalid()
				: (new LinkChanges($this->parser))->validate($sourceHtml, $changeSet)
			;
		}

		$operations = [];
		foreach ($changeSet['ops'] as $operation)
		{
			$result = $this->validateOperation($operation, $unchangedMarkup, $slideChanges);
			if (!$result->isSuccess())
			{
				return $result;
			}
			$operations[] = $result->getData()['operation'];
		}

		return (new Result())->setData(['operations' => $operations]);
	}

	private function validateOperation(mixed $operation, ?callable $unchangedMarkup, ?callable $slideChanges): Result
	{
		if (!is_array($operation) || !in_array($operation['type'] ?? null, self::OPERATION_TYPES, true))
		{
			return $this->invalid();
		}
		$id = $operation['id'] ?? null;
		if (!is_int($id) && (!is_float($id) || !is_finite($id) || floor($id) !== $id))
		{
			return $this->invalid();
		}
		if ($id < 1)
		{
			return $this->invalid();
		}
		if (is_float($id) && $id < (float)PHP_INT_MAX)
		{
			$operation['id'] = (int)$id;
		}

		if ($operation['type'] === 'setInnerHTML')
		{
			if (!is_string($operation['html'] ?? null))
			{
				return $this->invalid();
			}

			$slideDecision = $slideChanges === null ? null : $slideChanges($operation);
			if ($slideDecision === false)
			{
				return $this->invalid();
			}
			$result = $slideDecision === true ? new Result() : $this->validateMarkup($operation['html']);
			if (!$result->isSuccess() && $unchangedMarkup !== null && $unchangedMarkup($operation))
			{
				$result = new Result();
			}
			if ($result->isSuccess())
			{
				$result->setData(['operation' => $operation]);
			}

			return $result;
		}

		if (
			!is_string($operation['name'] ?? null)
			|| !array_key_exists('value', $operation)
			|| (!is_string($operation['value']) && $operation['value'] !== null)
		)
		{
			return $this->invalid();
		}

		$result = $this->validateAttribute($operation['name'], $operation['value']);
		if ($result->isSuccess())
		{
			$result->setData(['operation' => $operation]);
		}

		return $result;
	}

	public static function isAllowedMarkupTag(string $tag): bool
	{
		return in_array($tag, self::ALLOWED_TAGS, true);
	}

	public function validateSlide(string $html, bool $copy): bool
	{
		if (str_contains($html, '--!>') || preg_match(self::SERVER_CODE, $html))
		{
			return false;
		}
		if (!$copy)
		{
			return $this->validateMarkup($html, slide: true)->isSuccess();
		}

		foreach ($this->parser->parse($html) as $element)
		{
			if ($element['tag'] === 'script')
			{
				return false;
			}
			foreach ($element['attributes'] as $attribute)
			{
				if (str_starts_with($attribute['name'], 'on'))
				{
					return false;
				}
			}
		}

		return true;
	}

	private function validateMarkup(string $html, bool $slide = false): Result
	{
		if (preg_match(self::SERVER_CODE, $html))
		{
			return $this->invalid();
		}
		$malformedComment = false;
		$elements = $this->parser->parse($html, malformedComment: $malformedComment);
		if ($malformedComment)
		{
			return $this->invalid();
		}
		foreach ($elements as $element)
		{
			$tag = $element['tag'];
			$allowed = self::isAllowedMarkupTag($tag)
				|| ($slide ? in_array($tag, self::SLIDE_TAGS, true) : str_contains($tag, '-'))
			;
			if (!$allowed)
			{
				return $this->invalid();
			}
			foreach ($element['attributes'] as $attribute)
			{
				$result = $this->validateAttribute($attribute['name'], HtmlSourceParser::attributeValue($attribute), false);
				if (!$result->isSuccess())
				{
					return $result;
				}
			}
		}

		return new Result();
	}

	private function validateAttribute(string $name, ?string $value, bool $literal = true): Result
	{
		$name = HtmlSourceParser::normalizeAttributeName($name);
		if (
			preg_match('/^[a-z_:][\w:.-]*\z/i', $name) !== 1
			|| str_starts_with($name, 'on')
			|| in_array($name, self::FORBIDDEN_ATTRIBUTES, true)
		)
		{
			return $this->invalid();
		}
		if ($value === null)
		{
			return new Result();
		}
		if ($literal && preg_match(self::SERVER_CODE, $value))
		{
			return $this->invalid();
		}
		if ($name === 'style' && preg_match('/javascript:|expression\s*\(|behavior\s*:|-moz-binding/i', $value))
		{
			return $this->invalid();
		}

		if ($name === 'srcset')
		{
			return $this->validateSrcset($value, $literal);
		}

		return in_array($name, self::URL_ATTRIBUTES, true) ? $this->validateUrl($name, $value, $literal) : new Result();
	}

	private function validateSrcset(string $value, bool $literal): Result
	{
		foreach (explode(',', $value) as $candidate)
		{
			$matched = preg_match(self::SRCSET_URL, $candidate, $match);
			if ($matched === false)
			{
				return $this->invalid();
			}
			if ($matched === 0)
			{
				continue;
			}
			$result = $this->validateUrl('srcset', $match[1], $literal);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		return new Result();
	}

	private function validateUrl(string $attribute, string $url, bool $literal): Result
	{
		$normalized = preg_replace('/[\x00-\x20\x7f]/', '', $url);
		if (!$literal && preg_match('/&[a-zA-Z][a-zA-Z0-9]*;/', $normalized ?? ''))
		{
			return $this->invalid();
		}
		if ($normalized === null || !str_contains($normalized, ':'))
		{
			return new Result();
		}
		$scheme = mb_strtolower((string)strstr($normalized, ':', true));
		if (preg_match('~[/?#]~', $scheme) || in_array($scheme, ['http', 'https', 'mailto', 'tel', 'sms'], true))
		{
			return new Result();
		}
		if (
			$scheme === 'data'
			&& in_array($attribute, ['src', 'srcset'], true)
			&& preg_match('~^data:image/(png|jpe?g|gif|webp|avif|bmp);~i', $normalized) === 1
		)
		{
			return new Result();
		}

		return $this->invalid();
	}

	private function invalid(): Result
	{
		Loc::loadMessages(__DIR__ . '/ChangeSetApplier.php');
		$message = (string)Loc::getMessage('VISUALEDITOR_CHANGESET_REJECTED');

		return (new Result())->addError(new EditorRefusal($message, 'write-rejected', $message));
	}

}
