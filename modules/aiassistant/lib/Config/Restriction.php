<?php

namespace Bitrix\AiAssistant\Config;

use Bitrix\Main\Application;

final class Restriction
{
	private const PORTAL_ZONE_BLACKLIST = ['cn'];

	private static ?Restriction $instance = null;
	private static ?bool $isAvailable = null;

	private function __construct()
	{
	}

	public static function getInstance(): self
	{
		if (self::$instance === null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function isAvailable(): bool
	{
		self::$isAvailable ??= $this->isAvailableInternal();

		return self::$isAvailable;
	}

	private function isAvailableInternal(): bool
	{
		$portalZone = Application::getInstance()->getLicense()->getRegion() ?? 'ru';

		return !in_array($portalZone, self::PORTAL_ZONE_BLACKLIST, true);
	}
}
