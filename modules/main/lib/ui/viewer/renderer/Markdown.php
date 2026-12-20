<?php

namespace Bitrix\Main\UI\Viewer\Renderer;

use Bitrix\Main\Loader;

class Markdown extends Renderer
{
	public const JS_TYPE_MARKDOWN = 'markdown';

	public const SIZE_RESTRICTION = 2097152;

	public static function getJsType()
	{
		return self::JS_TYPE_MARKDOWN;
	}

	public static function getSizeRestriction()
	{
		return self::SIZE_RESTRICTION;
	}

	public static function getAllowedContentTypes()
	{
		return [
			'text/markdown',
		];
	}

	public static function isSupportedByViewer(): bool
	{
		return Loader::includeModule('ui') && class_exists(static::getViewerItemMarker());
	}

	protected static function getViewerItemMarker(): string
	{
		return 'Bitrix\\UI\\Viewer\\MarkdownItem';
	}

	public function render()
	{
		return null;
	}

	public function getData()
	{
		return [
			'src' => $this->sourceUri,
		];
	}
}
