<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Main\UI\Viewer\Transformation\Document;
use Bitrix\Main\UI\Viewer\Transformation\Video;
use Bitrix\Main\Web\MimeType;

/**
 * Decides which thumbnail a file gets by the name of its Disk object or version only (#187674).
 */
final class ThumbnailKindResolver
{
	private const SVG_EXTENSION = 'svg';
	// The transformer makes no picture of a web page: LibreOffice opens it in Writer/Web, which has no jpg export.
	private const HTML_MIME_TYPE = 'text/html';

	public function resolve(string $diskName): ?ThumbnailKind
	{
		$extension = mb_strtolower((string)getFileExtension($diskName));
		if ($extension === '')
		{
			return null;
		}

		if ($extension === self::SVG_EXTENSION)
		{
			return ThumbnailKind::Svg;
		}

		$mimeType = MimeType::getByFileExtension($extension);
		if (in_array($mimeType, Video::getInputContentTypes(), true))
		{
			return ThumbnailKind::Video;
		}

		if ($mimeType !== self::HTML_MIME_TYPE && in_array($mimeType, Document::getInputContentTypes(), true))
		{
			return ThumbnailKind::Document;
		}

		return null;
	}

	public function isWithinSizeLimit(ThumbnailKind $kind, int $size): bool
	{
		if ($size <= 0)
		{
			return false;
		}

		$maxSize = match ($kind)
		{
			ThumbnailKind::Video => (int)(new Video())->getInputMaxSize(),
			ThumbnailKind::Document => (int)(new Document())->getInputMaxSize(),
			ThumbnailKind::Svg => ThumbnailSettings::getSvgMaxBytes(),
		};

		return $size <= $maxSize;
	}
}
