<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Internal\Repository\Thumbnail\FilePreviewRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\Svg\SvgSanitizer;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\UI\Viewer\PreviewManager;
use Psr\Log\LoggerInterface;

/**
 * Renders the thumbnail of an SVG file on the portal itself: the bytes are untrusted, so only the document
 * rebuilt by {@see SvgSanitizer} reaches Imagick, and Imagick works under resource limits. The result is
 * a jpeg on white saved as `PREVIEW_IMAGE_ID` of the source `b_file`.
 *
 * Imagick is not a required extension: without it, or without its SVG reader, the answer is `unavailable`.
 */
final class SvgThumbnailRasterizer
{
	public const ERROR_UNAVAILABLE = 'unavailable';
	public const ERROR_TOO_LARGE = 'too_large';
	public const ERROR_SANITIZE_FAILED = 'sanitize_failed';
	public const ERROR_CONVERSION_FAILED = 'conversion_failed';
	public const ERROR_TIMEOUT = 'timeout';

	private const MAX_IMAGE_PIXELS = 25_000_000;
	private const MAX_PREVIEW_SIDE = 1280;
	private const JPEG_QUALITY = 85;
	public const MAX_CONVERSION_TIME = 10;
	private const MAX_IMAGICK_MEMORY = 128 * 1024 * 1024;
	private const MAX_IMAGICK_MAP = 256 * 1024 * 1024;
	private const MAX_IMAGICK_DISK = 512 * 1024 * 1024;
	private const MAX_IMAGICK_THREADS = 1;
	private const PREVIEW_NAME = 'svg-thumbnail.jpg';

	private const NUMBER = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?';
	private const LENGTH = self::NUMBER . '(?:px|pt|pc|mm|cm|in|em|ex|rem|%)?';
	private const SEPARATOR = '(?:\s*,\s*|\s+)';
	private const IDENTIFIER = '[A-Za-z0-9_][A-Za-z0-9_.:\-]*';
	private const KEYWORD = '[A-Za-z][A-Za-z\-]*';
	private const NUMBER_LIST = self::NUMBER . '(?:' . self::SEPARATOR . self::NUMBER . ')*';
	private const LENGTH_LIST = self::LENGTH . '(?:' . self::SEPARATOR . self::LENGTH . ')*';
	private const DASH_ARRAY = 'none|' . self::NUMBER . '%?(?:' . self::SEPARATOR . self::NUMBER . '%?)*';
	private const COLOR = '#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})'
		. '|(?:rgba?|hsla?)\(\s*' . self::NUMBER . '%?(?:(?:\s*[,\/]\s*|\s+)' . self::NUMBER . '%?)*\s*\)'
		. '|[A-Za-z]+';
	private const LOCAL_URL = 'url\(\s*#' . self::IDENTIFIER . '\s*\)';
	private const PAINT = '(?:' . self::LOCAL_URL . ')(?:\s+(?:' . self::COLOR . '))?|' . self::COLOR;
	private const REFERENCE = self::LOCAL_URL . '|none';
	private const TRANSFORM = '(?:\s*,?\s*(?:matrix|translate|scale|rotate|skewX|skewY)\s*\(\s*'
		. self::NUMBER_LIST . '\s*\))+';
	private const PATH_DATA = '[MmZzLlHhVvCcSsQqTtAa0-9eE+\-.,\s]*';
	private const FONT_FAMILY = '[\p{L}\p{N} ,_\-]+';
	private const PRESERVE_ASPECT_RATIO = '(?:none|x(?:Min|Mid|Max)Y(?:Min|Mid|Max))(?:\s+(?:meet|slice))?';

	/**
	 * What a style property or a presentation attribute may hold on the way to the renderer.
	 */
	private const PRESENTATION_GRAMMAR = [
		'fill' => self::PAINT,
		'stroke' => self::PAINT,
		'stop-color' => self::COLOR,
		'fill-opacity' => self::NUMBER . '%?',
		'stroke-opacity' => self::NUMBER . '%?',
		'stop-opacity' => self::NUMBER . '%?',
		'opacity' => self::NUMBER . '%?',
		'stroke-width' => self::LENGTH,
		'stroke-dashoffset' => self::LENGTH,
		'stroke-miterlimit' => self::NUMBER,
		'stroke-dasharray' => self::DASH_ARRAY,
		'fill-rule' => self::KEYWORD,
		'clip-rule' => self::KEYWORD,
		'stroke-linecap' => self::KEYWORD,
		'stroke-linejoin' => self::KEYWORD,
		'clip-path' => self::REFERENCE,
		'mask' => self::REFERENCE,
		'font-family' => self::FONT_FAMILY,
		'font-size' => self::LENGTH . '|' . self::KEYWORD,
		'font-style' => self::KEYWORD,
		'font-weight' => '\d{1,4}|' . self::KEYWORD,
		'text-anchor' => self::KEYWORD,
		'dominant-baseline' => self::KEYWORD,
		'letter-spacing' => self::LENGTH . '|' . self::KEYWORD,
		'display' => self::KEYWORD,
		'visibility' => self::KEYWORD,
		'overflow' => self::KEYWORD,
		'vector-effect' => self::KEYWORD,
	];

	/**
	 * What any other attribute the sanitizer keeps may hold on the way to the renderer.
	 */
	private const ATTRIBUTE_GRAMMAR = [
		'id' => self::IDENTIFIER,
		'class' => self::IDENTIFIER . '(?:\s+' . self::IDENTIFIER . ')*',
		'transform' => self::TRANSFORM,
		'gradienttransform' => self::TRANSFORM,
		'patterntransform' => self::TRANSFORM,
		'd' => self::PATH_DATA,
		'points' => self::NUMBER_LIST,
		'viewbox' => self::NUMBER_LIST,
		'x' => self::LENGTH_LIST,
		'y' => self::LENGTH_LIST,
		'dx' => self::LENGTH_LIST,
		'dy' => self::LENGTH_LIST,
		'x1' => self::LENGTH,
		'y1' => self::LENGTH,
		'x2' => self::LENGTH,
		'y2' => self::LENGTH,
		'cx' => self::LENGTH,
		'cy' => self::LENGTH,
		'r' => self::LENGTH,
		'rx' => self::LENGTH,
		'ry' => self::LENGTH,
		'fx' => self::LENGTH,
		'fy' => self::LENGTH,
		'fr' => self::LENGTH,
		'width' => self::LENGTH,
		'height' => self::LENGTH,
		'offset' => self::NUMBER . '%?',
		'version' => self::NUMBER,
		'preserveaspectratio' => self::PRESERVE_ASPECT_RATIO,
		'clippathunits' => self::KEYWORD,
		'maskunits' => self::KEYWORD,
		'maskcontentunits' => self::KEYWORD,
		'gradientunits' => self::KEYWORD,
		'patternunits' => self::KEYWORD,
		'patterncontentunits' => self::KEYWORD,
		'spreadmethod' => self::KEYWORD,
		'href' => '#' . self::IDENTIFIER,
		'xlink:href' => '#' . self::IDENTIFIER,
	];

	/**
	 * The same characters in text are replaced by look-alikes, so the caption stays readable.
	 */
	private const RENDERER_TEXT_REPLACEMENTS = [
		'"' => "\u{201D}",
		"'" => "\u{2019}",
		'\\' => "\u{29F5}",
		'{' => '(',
		'}' => ')',
		'@' => "\u{FF20}",
	];

	private SvgSanitizer $sanitizer;
	private PreviewManager $previewManager;
	private FilePreviewRepository $previews;
	private LoggerInterface $logger;
	/** @var \Closure(): bool */
	private \Closure $svgSupportProbe;

	/**
	 * @param (\Closure(): bool)|null $svgSupportProbe Whether Imagick can read SVG on this portal.
	 */
	public function __construct(
		?SvgSanitizer $sanitizer = null,
		?PreviewManager $previewManager = null,
		?LoggerInterface $logger = null,
		?\Closure $svgSupportProbe = null,
		?FilePreviewRepository $previews = null,
	)
	{
		$this->sanitizer = $sanitizer ?? new SvgSanitizer();
		$this->previewManager = $previewManager ?? new PreviewManager();
		$this->previews = $previews ?? new FilePreviewRepository();
		$this->logger = $logger ?? LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail');
		$this->svgSupportProbe = $svgSupportProbe ?? self::isImagickSvgSupported(...);
	}

	/**
	 * @return Result On success `getData()['previewImageId']` is the `b_file` of the jpeg.
	 */
	public function rasterize(int $bFileId): Result
	{
		try
		{
			$result = $this->process($bFileId);
		}
		catch (\Throwable $exception)
		{
			$result = self::failure(self::ERROR_CONVERSION_FAILED);
			$this->log('error', $bFileId, self::ERROR_CONVERSION_FAILED, ['exceptionClass' => $exception::class]);

			return $result;
		}

		if (!$result->isSuccess())
		{
			$this->log('warning', $bFileId, (string)$result->getError()?->getCode());
		}

		return $result;
	}

	private function process(int $bFileId): Result
	{
		if (!($this->svgSupportProbe)())
		{
			return self::failure(self::ERROR_UNAVAILABLE);
		}

		$sourceFile = $bFileId > 0 ? \CFile::getFileArray($bFileId) : false;
		if (!is_array($sourceFile))
		{
			return self::failure(self::ERROR_CONVERSION_FAILED);
		}

		$maxBytes = ThumbnailSettings::getSvgMaxBytes();
		if ((int)($sourceFile['FILE_SIZE'] ?? 0) > $maxBytes)
		{
			return self::failure(self::ERROR_TOO_LARGE);
		}

		$existingPreviewImageId = $this->getExistingPreviewImageId($bFileId);
		if ($existingPreviewImageId > 0)
		{
			return (new Result())->setData(['previewImageId' => $existingPreviewImageId]);
		}

		$bytes = $this->readSource($bFileId, $maxBytes);
		if ($bytes === null)
		{
			return self::failure(self::ERROR_CONVERSION_FAILED);
		}
		if (strlen($bytes) > $maxBytes)
		{
			return self::failure(self::ERROR_TOO_LARGE);
		}

		$sanitized = $this->sanitizer->sanitize($bytes);
		$sanitized = $sanitized === null ? null : self::prepareForRenderer($sanitized);
		if ($sanitized === null)
		{
			return self::failure(self::ERROR_SANITIZE_FAILED);
		}

		return $this->convert($bFileId, $sanitized);
	}

	private function readSource(int $bFileId, int $maxBytes): ?string
	{
		$file = \CFile::makeFileArray($bFileId);
		$path = is_array($file) ? (string)($file['tmp_name'] ?? '') : '';
		if ($path === '' || !is_file($path))
		{
			return null;
		}

		$bytes = file_get_contents($path, false, null, 0, $maxBytes + 1);

		return is_string($bytes) ? $bytes : null;
	}

	private function getExistingPreviewImageId(int $bFileId): int
	{
		foreach ($this->previews->findPreviewImageIds($bFileId) as $previewImageId)
		{
			if (is_array(\CFile::getFileArray($previewImageId)))
			{
				return $previewImageId;
			}
		}

		return 0;
	}

	private function convert(int $bFileId, string $svg): Result
	{
		$startedAt = microtime(true);
		$image = null;
		$flattened = null;
		$tempFilePath = '';
		$previousLimits = [];
		$previewImageId = 0;
		$isAttached = false;

		try
		{
			$previousLimits = self::configureImagickResourceLimits();

			$image = new \Imagick();
			$image->setBackgroundColor(new \ImagickPixel('white'));
			$image->setFormat('SVG');
			$image->pingImageBlob($svg);
			if (self::hasTooManyPixels($image))
			{
				return self::failure(self::ERROR_TOO_LARGE);
			}

			$image->clear();
			$image->setBackgroundColor(new \ImagickPixel('white'));
			$image->setFormat('SVG');
			$image->readImageBlob($svg);
			if (self::hasTooManyPixels($image))
			{
				return self::failure(self::ERROR_TOO_LARGE);
			}
			if (self::isTimedOut($startedAt))
			{
				return self::failure(self::ERROR_TIMEOUT);
			}

			$image->setImageBackgroundColor(new \ImagickPixel('white'));
			$flattened = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
			if (max($flattened->getImageWidth(), $flattened->getImageHeight()) > self::MAX_PREVIEW_SIDE)
			{
				$flattened->thumbnailImage(self::MAX_PREVIEW_SIDE, self::MAX_PREVIEW_SIDE, true);
			}
			$flattened->setImageFormat('jpeg');
			$flattened->setImageCompressionQuality(self::JPEG_QUALITY);
			$flattened->setImagePage(0, 0, 0, 0);
			$flattened->stripImage();

			$tempFilePath = \CTempFile::GetFileName(self::PREVIEW_NAME);
			if (!CheckDirPath($tempFilePath) || !$flattened->writeImage('jpeg:' . $tempFilePath))
			{
				return self::failure(self::ERROR_CONVERSION_FAILED);
			}
			if (self::isTimedOut($startedAt))
			{
				return self::failure(self::ERROR_TIMEOUT);
			}

			$previewFile = \CFile::makeFileArray($tempFilePath, 'image/jpeg');
			if (!is_array($previewFile))
			{
				return self::failure(self::ERROR_CONVERSION_FAILED);
			}
			$previewFile['name'] = self::PREVIEW_NAME;
			$previewFile['type'] = 'image/jpeg';
			$previewFile['MODULE_ID'] = 'main';

			$previewImageId = (int)\CFile::saveFile($previewFile, 'main_preview', true, true);
			if ($previewImageId <= 0)
			{
				return self::failure(self::ERROR_CONVERSION_FAILED);
			}

			if (!$this->previewManager->setPreviewImageId($bFileId, $previewImageId)->isSuccess())
			{
				return self::failure(self::ERROR_CONVERSION_FAILED);
			}
			$isAttached = true;

			return (new Result())->setData(['previewImageId' => $previewImageId]);
		}
		catch (\Throwable $exception)
		{
			return self::failure(
				self::isTimedOut($startedAt, $exception) ? self::ERROR_TIMEOUT : self::ERROR_CONVERSION_FAILED,
			);
		}
		finally
		{
			foreach ([$flattened, $image] as $imagick)
			{
				if ($imagick instanceof \Imagick)
				{
					$imagick->clear();
					$imagick->destroy();
				}
			}
			if ($tempFilePath !== '' && is_file($tempFilePath))
			{
				unlink($tempFilePath);
			}
			if ($previewImageId > 0 && !$isAttached)
			{
				\CFile::delete($previewImageId);
			}
			self::restoreImagickResourceLimits($previousLimits);
		}
	}

	/**
	 * Imagick does not draw SVG itself: it translates the document into its own drawing language, and some
	 * values, such as `points` and `stroke-dasharray`, go there without quotes, so a word after the numbers
	 * would be read as a new drawing command. Which values a given Imagick quotes is not ours to rely on, so
	 * every attribute and every style property has to fit the grammar of its own value; what does not fit,
	 * or has no grammar here, is dropped. Text is drawn quoted, and its quotes, braces and `@` are replaced.
	 */
	private static function prepareForRenderer(string $svg): ?string
	{
		$document = new \DOMDocument();
		$previousErrors = libxml_use_internal_errors(true);
		try
		{
			$loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		}
		finally
		{
			libxml_clear_errors();
			libxml_use_internal_errors($previousErrors);
		}

		if (!$loaded || !$document->documentElement instanceof \DOMElement)
		{
			return null;
		}

		$xpath = new \DOMXPath($document);
		foreach ($xpath->query('//*') ?: [] as $element)
		{
			if ($element instanceof \DOMElement)
			{
				self::prepareAttributes($element);
			}
		}

		foreach ($xpath->query('//text()') ?: [] as $textNode)
		{
			if ($textNode instanceof \DOMCharacterData)
			{
				$text = strtr($textNode->data, self::RENDERER_TEXT_REPLACEMENTS);
				$textNode->data = (string)preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text);
			}
		}

		$prepared = $document->saveXML();

		return is_string($prepared) && $prepared !== '' ? $prepared : null;
	}

	private static function prepareAttributes(\DOMElement $element): void
	{
		foreach (iterator_to_array($element->attributes ?? []) as $attribute)
		{
			if (!$attribute instanceof \DOMAttr)
			{
				continue;
			}

			$name = strtolower($attribute->nodeName);
			if ($name === 'xmlns' || str_starts_with($name, 'xmlns:'))
			{
				continue;
			}

			$value = $name === 'style'
				? self::prepareStyle($attribute->value)
				: self::prepareValue(
					self::PRESENTATION_GRAMMAR[$name] ?? self::ATTRIBUTE_GRAMMAR[$name] ?? null,
					$attribute->value,
				)
			;

			if ($value === null || $value === '')
			{
				$element->removeAttributeNode($attribute);
			}
			elseif ($value !== $attribute->value)
			{
				$attribute->value = $value;
			}
		}
	}

	/**
	 * Only presentation properties whose value fits its grammar are kept, in the plain `name:value` form.
	 */
	private static function prepareStyle(string $style): ?string
	{
		$declarations = [];
		foreach (explode(';', $style) as $declaration)
		{
			if (!str_contains($declaration, ':'))
			{
				continue;
			}

			[$property, $value] = explode(':', $declaration, 2);
			$property = strtolower(trim($property));
			$value = self::prepareValue(self::PRESENTATION_GRAMMAR[$property] ?? null, $value);
			if ($value !== null && $value !== '')
			{
				$declarations[] = $property . ':' . $value;
			}
		}

		return $declarations === [] ? null : implode(';', $declarations);
	}

	/**
	 * @return string|null The value with its whitespace collapsed, or `null` when it does not fit the grammar.
	 */
	private static function prepareValue(?string $grammar, string $value): ?string
	{
		if ($grammar === null)
		{
			return null;
		}

		$value = trim($value, " \t\n\r");
		if (preg_match('/^(?:' . $grammar . ')$/Du', $value) !== 1)
		{
			return null;
		}

		return (string)preg_replace('/\s+/u', ' ', $value);
	}

	private static function isImagickSvgSupported(): bool
	{
		if (!extension_loaded('imagick') || !class_exists(\Imagick::class))
		{
			return false;
		}

		try
		{
			return !empty(\Imagick::queryFormats('SVG'));
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * @return array<int, int> Limits to restore, by resource type.
	 */
	private static function configureImagickResourceLimits(): array
	{
		$limits = [
			'Imagick::RESOURCETYPE_MEMORY' => self::MAX_IMAGICK_MEMORY,
			'Imagick::RESOURCETYPE_MAP' => self::MAX_IMAGICK_MAP,
			'Imagick::RESOURCETYPE_DISK' => self::MAX_IMAGICK_DISK,
			'Imagick::RESOURCETYPE_THREAD' => self::MAX_IMAGICK_THREADS,
			'Imagick::RESOURCETYPE_TIME' => self::MAX_CONVERSION_TIME,
		];
		$previousLimits = [];

		try
		{
			foreach ($limits as $resourceTypeName => $maximumLimit)
			{
				if (!defined($resourceTypeName))
				{
					continue;
				}

				$resourceType = (int)constant($resourceTypeName);
				$previousLimit = (int)\Imagick::getResourceLimit($resourceType);
				$limit = $previousLimit > 0 ? min($previousLimit, $maximumLimit) : $maximumLimit;

				$previousLimits[$resourceType] = $previousLimit;
				if (!\Imagick::setResourceLimit($resourceType, $limit))
				{
					throw new \RuntimeException('Could not configure an Imagick resource limit.');
				}
			}
		}
		catch (\Throwable $exception)
		{
			self::restoreImagickResourceLimits($previousLimits);

			throw $exception;
		}

		return $previousLimits;
	}

	/**
	 * @param array<int, int> $previousLimits
	 */
	private static function restoreImagickResourceLimits(array $previousLimits): void
	{
		foreach ($previousLimits as $resourceType => $previousLimit)
		{
			try
			{
				\Imagick::setResourceLimit($resourceType, $previousLimit);
			}
			catch (\Throwable)
			{
				continue;
			}
		}
	}

	private static function hasTooManyPixels(\Imagick $image): bool
	{
		$width = $image->getImageWidth();
		$height = $image->getImageHeight();
		if ($width <= 0 || $height <= 0)
		{
			return false;
		}

		return $width > intdiv(self::MAX_IMAGE_PIXELS, $height);
	}

	private static function isTimedOut(float $startedAt, ?\Throwable $exception = null): bool
	{
		if (microtime(true) - $startedAt >= self::MAX_CONVERSION_TIME)
		{
			return true;
		}

		if ($exception === null)
		{
			return false;
		}

		$message = mb_strtolower($exception->getMessage());

		return str_contains($message, 'time limit')
			|| str_contains($message, 'timeout')
			|| str_contains($message, 'timed out')
		;
	}

	private static function failure(string $code): Result
	{
		return (new Result())->addError(new Error('SVG thumbnail is not created: ' . $code, $code));
	}

	private function log(string $level, int $bFileId, string $event, array $context = []): void
	{
		try
		{
			$this->logger->log(
				$level,
				'disk.thumbnail.svg.' . $event,
				array_merge(['event' => $event, 'fileId' => $bFileId], $context),
			);
		}
		catch (\Throwable)
		{
			return;
		}
	}
}
