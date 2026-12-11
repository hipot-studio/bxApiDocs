<?php

namespace Bitrix\UI\Viewer;

/**
 * Tells server code of other modules that ui.viewer has the built-in Markdown item.
 * PHP and JS of the module are delivered in one update, so the class exists only where the item exists.
 *
 * Other modules check this class by its name, so the name and the namespace must not change.
 */
final class MarkdownItem
{
	public const JS_TYPE = 'markdown';
	public const JS_CLASS = 'BX.UI.Viewer.Markdown';
}
