<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Feature\RichTextFileAttachments;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Closure;
use Throwable;

final class Capability
{
	public const MODE_UPLOAD = 'upload';
	public const MODE_MAINTENANCE = 'maintenance';
	public const MODE_LEGACY = 'legacy';

	private readonly Closure $moduleAvailable;
	private readonly Closure $featureEnabled;

	public function __construct(?Closure $moduleAvailable = null, ?Closure $featureEnabled = null)
	{
		$this->moduleAvailable = $moduleAvailable ?? static fn(string $moduleId): bool => Loader::includeModule($moduleId);
		$this->featureEnabled = $featureEnabled
			?? static fn(): bool => Feature::isEnabled(RichTextFileAttachments::class);
	}

	public function resolveMode(bool $hasSavedAttachments, bool $readOnly): string
	{
		if (!$this->hasUiDiskApi())
		{
			return self::MODE_LEGACY;
		}

		if (!$readOnly && $this->canUpload())
		{
			return self::MODE_UPLOAD;
		}

		return $hasSavedAttachments ? self::MODE_MAINTENANCE : self::MODE_LEGACY;
	}

	private function canUpload(): bool
	{
		if (!class_exists(RichTextFileAttachments::class))
		{
			return false;
		}

		try
		{
			return ($this->moduleAvailable)('disk')
				&& ($this->featureEnabled)();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private function hasUiDiskApi(): bool
	{
		try
		{
			return ($this->moduleAvailable)('ui')
				&& interface_exists(\Bitrix\UI\RichText\Disk\ContextProvider::class)
				&& class_exists(\Bitrix\UI\RichText\Disk\SignedScope::class)
				&& class_exists(\Bitrix\UI\RichText\Disk\Proof::class);
		}
		catch (Throwable)
		{
			return false;
		}
	}
}
