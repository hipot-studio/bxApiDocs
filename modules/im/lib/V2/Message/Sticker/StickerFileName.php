<?php

namespace Bitrix\Im\V2\Message\Sticker;

use Bitrix\Main\IO\Path;

/**
 * The name a sticker file is stored under. The storage serves a file by that name, so the name says the
 * kind of the file: the animated kind is stored under an extension of its own, and a picture under the
 * extension of its kind of picture. Wherever a stored file is judged, it is held to the kind of its name.
 */
class StickerFileName
{
	/** The animated kind is stored under this extension; a sticker file of any other name is a picture */
	public const ANIMATED_EXTENSION = 'webm';

	/** @var array<string, string> the type a stored file is served with, by the extension it is stored under */
	private const MIME_BY_EXTENSION = [
		'jpg' => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png' => 'image/png',
		'webp' => 'image/webp',
		self::ANIMATED_EXTENSION => 'video/webm',
	];

	/** @var array<string, string> the extension a picture is stored under, by the type its upload declared */
	private const EXTENSION_BY_MIME = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/webp' => 'webp',
	];

	/**
	 * The extension a file is stored under by the word of the client: the extension it came with when a
	 * sticker may be stored under it, otherwise the one of the kind of picture its type declares. A type
	 * of no picture is the animated kind: the gate lets no other kind in.
	 */
	public static function extensionOfTheKind(string $name, string $mimeType): string
	{
		$extension = strtolower(Path::getExtension($name));
		if (isset(self::MIME_BY_EXTENSION[$extension]))
		{
			return $extension;
		}

		return self::EXTENSION_BY_MIME[strtolower($mimeType)] ?? self::ANIMATED_EXTENSION;
	}

	/**
	 * The type a file stored under the extension is served with.
	 */
	public static function mimeTypeOfExtension(string $extension): string
	{
		return self::MIME_BY_EXTENSION[$extension];
	}

	/**
	 * Whether a stored file carries the name a file of the given kind is stored under.
	 */
	public static function isNamedAsKind(string $name, StickerType $type): bool
	{
		$isNamedAsAnimation = strtolower(Path::getExtension($name)) === self::ANIMATED_EXTENSION;

		return $isNamedAsAnimation === ($type === StickerType::Webm);
	}
}
