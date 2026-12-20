<?php

declare(strict_types=1);

namespace Bitrix\AI\Image\Compression;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\File\Image\Imagick;

/**
 * Chooses the image engine the same way as Bitrix\Main\File\Image does:
 * Imagick when the main.imageEngine service is the Imagick engine, otherwise GD.
 */
class CanvasFactory
{
	private const MAIN_IMAGE_ENGINE = 'main.imageEngine';

	/**
	 * Returns a canvas of the chosen engine, or null if the engine extension is not available.
	 *
	 * @return Canvas|null
	 */
	public function create(): ?Canvas
	{
		if ($this->isImagickConfigured())
		{
			return $this->isImagickAvailable() ? new ImagickCanvas() : null;
		}

		return $this->isGdAvailable() ? new GdCanvas() : null;
	}

	protected function isImagickConfigured(): bool
	{
		$serviceLocator = ServiceLocator::getInstance();
		try
		{
			return
				$serviceLocator->has(self::MAIN_IMAGE_ENGINE)
				&& $serviceLocator->get(self::MAIN_IMAGE_ENGINE) instanceof Imagick
			;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function isImagickAvailable(): bool
	{
		return ImagickCanvas::isAvailable();
	}

	protected function isGdAvailable(): bool
	{
		return GdCanvas::isAvailable();
	}
}
