<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Access;

use Bitrix\Disk\UI\Viewer\Renderer\Markdown as DiskMarkdown;
use Bitrix\Main\UI\Viewer\PreviewManager;
use Bitrix\Main\UI\Viewer\Renderer;

/**
 * Tells whether the original of a file may be shown to whom the download of it is banned.
 * The viewer needs the original only for the types it draws by itself; the rest it opens by a view or a stub.
 */
final class ShowOriginalPolicy
{
	private const RENDERERS_OF_ORIGINAL = [
		Renderer\Image::class,
		Renderer\Video::class,
		Renderer\Audio::class,
		Renderer\Pdf::class,
		Renderer\Code::class,
		Renderer\Markdown::class,
		DiskMarkdown::class,
	];

	/**
	 * @param array $fileData Row of b_file: CONTENT_TYPE, FILE_SIZE, ORIGINAL_NAME.
	 * @param string $name Name of the object of the disk, it takes precedence over the stored name.
	 * @return bool
	 */
	public function isShownByViewer(array $fileData, string $name): bool
	{
		// The renderer of the original itself: a transformation would turn a document into a pdf.
		$rendererClass = (new PreviewManager())->getRenderClassByFile([
			'contentType' => (string)($fileData['CONTENT_TYPE'] ?? ''),
			'originalName' => $name !== '' ? $name : (string)($fileData['ORIGINAL_NAME'] ?? ''),
			'size' => isset($fileData['FILE_SIZE']) ? (int)$fileData['FILE_SIZE'] : null,
		]);

		return \in_array($rendererClass, self::RENDERERS_OF_ORIGINAL, true);
	}
}
