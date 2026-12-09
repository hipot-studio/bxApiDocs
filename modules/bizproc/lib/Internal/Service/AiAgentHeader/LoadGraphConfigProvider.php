<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentHeader;

use Bitrix\Bizproc\Public\Feature\AiAgent\HeaderLoadGraphFlag;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityServiceInterface;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;

final class LoadGraphConfigProvider
{
	public const SOURCE_DEMO = 'demo';
	public const DEMO_INTERVAL_MS = 2500;

	private readonly RegionAvailabilityServiceInterface $regionAvailabilityService;

	public function __construct(?RegionAvailabilityServiceInterface $regionAvailabilityService = null)
	{
		$this->regionAvailabilityService = $regionAvailabilityService
			?? ServiceLocator::getInstance()->get(RegionAvailabilityServiceInterface::class)
		;
	}

	/**
	 * Returns the client config of the live load graph in the header of the AI agents section,
	 * or null when the graph must not be loaded.
	 *
	 * @return array{source: string, isDemo: bool, intervalMs: int}|null
	 */
	public function getClientConfig(): ?array
	{
		if (!Feature::isEnabled(HeaderLoadGraphFlag::class))
		{
			return null;
		}

		if (!$this->regionAvailabilityService->isAvailable())
		{
			return null;
		}

		return [
			'source' => self::SOURCE_DEMO,
			'isDemo' => true,
			'intervalMs' => self::DEMO_INTERVAL_MS,
		];
	}
}
