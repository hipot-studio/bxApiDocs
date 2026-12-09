<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Service\RestrictedTracking;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The journaling term of a template under the restricted tracking of the portal ({@see RestrictedTracking}):
 * enabling starts a term of seven days, enabling again while it lasts does not prolong it.
 */
final class TemplateTrackingService
{
	public const TERM = 7 * 86400;

	private const MODULE_ID = 'bizproc';
	private const OPTION_PREFIX = 'tpl_track_on_';

	public function isRestricted(): bool
	{
		return ServiceLocator::getInstance()->get('bizproc.service.trackingService') instanceof RestrictedTracking;
	}

	/**
	 * @return int|null unix time the term ends at, null - the template is not journaled
	 */
	public function getActiveTill(int $templateId): ?int
	{
		$enabledAt = (int)Option::get(self::MODULE_ID, $this->getOptionName($templateId), 0);
		if ($enabledAt <= 0)
		{
			return null;
		}

		$till = $enabledAt + self::TERM;

		return $till > time() ? $till : null;
	}

	public function enable(int $templateId): void
	{
		if ($this->getActiveTill($templateId) === null)
		{
			Option::set(self::MODULE_ID, $this->getOptionName($templateId), time());
		}
	}

	public function disable(int $templateId): void
	{
		$optionName = $this->getOptionName($templateId);
		if (Option::get(self::MODULE_ID, $optionName) !== '')
		{
			Option::delete(self::MODULE_ID, ['name' => $optionName]);
		}
	}

	public function applyTrackOnField(int $templateId, mixed $value): void
	{
		if ($value === 'Y')
		{
			$this->enable($templateId);
		}
		else
		{
			$this->disable($templateId);
		}
	}

	private function getOptionName(int $templateId): string
	{
		return self::OPTION_PREFIX . $templateId;
	}
}
