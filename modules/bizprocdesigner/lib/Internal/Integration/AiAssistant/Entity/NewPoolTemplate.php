<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Internal\Service\Container as BizprocContainer;

/**
 * Shape of a pool the external agent adds: the size and the lanes the poolnode description gives a pool dropped
 * from the editor palette, and the activity name that stands in for an empty title.
 */
final class NewPoolTemplate
{
	private const POOL_CODE = 'poolnode';
	private const LANES_KEY = 'poolLanes';
	private const DEFAULT_LANES = [['id' => 'lane0']];

	public function __construct(
		public readonly int $width,
		public readonly int $height,
		public readonly array $lanes,
		public readonly string $name = '',
	) {}

	public static function fromDescription(?ActivityDescription $description): self
	{
		$settings = $description?->getNodeSettings();

		$lanes = null;
		foreach ($settings?->params ?? [] as $param)
		{
			if ($param->key === self::LANES_KEY)
			{
				$lanes = $param->toArray()[self::LANES_KEY];
			}
		}

		return new self(
			self::readDimension($settings?->width, PoolSnapshot::DEFAULT_WIDTH),
			self::readDimension($settings?->height, PoolSnapshot::DEFAULT_HEIGHT),
			is_array($lanes) && $lanes !== [] ? $lanes : self::DEFAULT_LANES,
			$description?->getName() ?? '',
		);
	}

	public static function resolve(): self
	{
		return self::fromDescription(
			BizprocContainer::instance()->getActivitySearcherService()->searchByCode(self::POOL_CODE),
		);
	}

	private static function readDimension(?int $value, int $default): int
	{
		return $value !== null && $value > 0 ? $value : $default;
	}
}
