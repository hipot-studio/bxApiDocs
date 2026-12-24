<?php

declare(strict_types=1);

namespace Bitrix\Disk\UI\Viewer\Renderer;

use Bitrix\Main\UI\Viewer\Renderer\Stub;

/**
 * The stub of Disk for a document locked with a password: a type of its own, because the viewer builds
 * its built-in item for the unknown type whatever class the node names.
 */
final class PasswordProtected extends Stub
{
	public const JS_TYPE = 'disk-password-protected';

	public static function getJsType(): string
	{
		return self::JS_TYPE;
	}
}
