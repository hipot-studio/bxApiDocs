<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Public\Features\DocumentThumbnailsFlag;
use Bitrix\Disk\Public\Features\VideoThumbnailsFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Transformer\WellKnownControllerCommand;

/**
 * Switches and limits of background thumbnails. Every value is a module option and changes without a deploy;
 * a missing or broken value falls back to its default.
 */
final class ThumbnailSettings
{
	private const TRANSFORMER_MODULE_ID = 'transformer';
	private const CONTROLLER_RESOLVER_SERVICE = 'transformer.service.http.controllerResolver';
	private const CONTROLLER_QUEUE = 'main_preview';

	private const DEFAULT_RETRY_INTERVALS = [300, 900, 3600, 14400, 43200];

	/**
	 * Whether the transformer can take commands of a kind, by kind value. Kept until the end of the hit.
	 *
	 * @var array<string, bool>
	 */
	private static array $transformerReady = [];

	public static function isKindEnabled(ThumbnailKind $kind): bool
	{
		$flag = match ($kind)
		{
			ThumbnailKind::Svg => null,
			ThumbnailKind::Video => VideoThumbnailsFlag::class,
			ThumbnailKind::Document => DocumentThumbnailsFlag::class,
		};

		if ($flag === null)
		{
			return true;
		}

		if (!Feature::isEnabled($flag))
		{
			return false;
		}

		return self::$transformerReady[$kind->value] ??= self::isTransformerReady($kind);
	}

	/**
	 * The transformer answered that no controller is configured (code 40): video and documents are
	 * not sent until the end of the hit.
	 */
	public static function markControllerMissing(): void
	{
		self::$transformerReady[ThumbnailKind::Video->value] = false;
		self::$transformerReady[ThumbnailKind::Document->value] = false;
	}

	/**
	 * Whether a document is queued right on upload, new version and attachment. Off by default:
	 * a document is then queued when it is shown, until the pool of the transformer grows.
	 */
	public static function isDocumentEagerEnabled(): bool
	{
		return Option::get(Driver::INTERNAL_MODULE_ID, 'thumbnail_document_eager', 'N') === 'Y';
	}

	public static function getVideoBudgetPer5Minutes(): int
	{
		return self::getInt('thumbnail_budget_video_5m', 6, 0);
	}

	public static function getTotalBudgetPer5Minutes(): int
	{
		return self::getInt('thumbnail_budget_total_5m', 60, 0);
	}

	public static function getDailyBudget(): int
	{
		return self::getInt('thumbnail_budget_day', 1200, 0);
	}

	public static function getDocumentPauseSeconds(): int
	{
		return self::getInt('thumbnail_document_pause', 300, 0);
	}

	public static function getVideoFrameGraceSeconds(): int
	{
		return self::getInt('thumbnail_video_frame_grace', 120, 0);
	}

	/**
	 * Delays before each next attempt, in seconds; their count is the limit of attempts.
	 *
	 * @return int[]
	 */
	public static function getRetryIntervals(): array
	{
		$value = (string)Option::get(Driver::INTERNAL_MODULE_ID, 'thumbnail_retry_intervals', '');

		$intervals = [];
		foreach (explode(',', $value) as $item)
		{
			$item = trim($item);
			if (!self::isNonNegativeInteger($item) || (int)$item <= 0)
			{
				return self::DEFAULT_RETRY_INTERVALS;
			}

			$intervals[] = (int)$item;
		}

		return $intervals;
	}

	/**
	 * Files queued per showing. Off by default: the rollout waves turn lazy requests on with the option.
	 */
	public static function getLazyLimit(): int
	{
		return self::getInt('thumbnail_lazy_limit', 0, 0);
	}

	public static function getSvgMaxBytes(): int
	{
		return self::getInt('thumbnail_svg_max_bytes', 5242880, 1);
	}

	public static function getSvgPerTick(): int
	{
		return self::getInt('thumbnail_svg_per_tick', 2, 0);
	}

	public static function getTickSeconds(): int
	{
		return self::getInt('thumbnail_tick_seconds', 20, 1);
	}

	public static function getSentTimeoutSeconds(): int
	{
		return self::getInt('thumbnail_sent_timeout', 86400, 1);
	}

	public static function getRetentionDays(): int
	{
		return self::getInt('thumbnail_retention_days', 7, 1);
	}

	private static function isTransformerReady(ThumbnailKind $kind): bool
	{
		try
		{
			if (
				!ModuleManager::isModuleInstalled(self::TRANSFORMER_MODULE_ID)
				|| !Loader::includeModule(self::TRANSFORMER_MODULE_ID)
			)
			{
				return false;
			}

			$command = match ($kind)
			{
				ThumbnailKind::Video => WellKnownControllerCommand::Video,
				default => WellKnownControllerCommand::Document,
			};
			$controllerUrl = ServiceLocator::getInstance()
				->get(self::CONTROLLER_RESOLVER_SERVICE)
				->resolveControllerUrl($command->value, self::CONTROLLER_QUEUE)
			;

			return !empty($controllerUrl);
		}
		catch (\Throwable $exception)
		{
			LoggerFactory::create('thumbnail', feature: 'thumbnail')->error(
				'Transformer controller could not be resolved: {message}',
				['message' => $exception->getMessage(), 'kind' => $kind->value],
			);

			return false;
		}
	}

	private static function getInt(string $name, int $default, int $min): int
	{
		$value = trim((string)Option::get(Driver::INTERNAL_MODULE_ID, $name, (string)$default));
		if (!self::isNonNegativeInteger($value) || (int)$value < $min)
		{
			return $default;
		}

		return (int)$value;
	}

	private static function isNonNegativeInteger(string $value): bool
	{
		return preg_match('/^[0-9]+$/D', $value) === 1;
	}
}
