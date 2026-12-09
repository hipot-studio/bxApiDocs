<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Option;

/**
 * Controls new links and onboarding only. Existing links remain readable and detachable when disabled.
 * The legacy option provides the default until the standard feature flag is explicitly configured.
 */
final class TaskLinkFeature extends AbstractFlag
{
	public const OPTION_NAME = 'checklist_task_link_enabled';
	public const OPTION_ENABLED_TS = 'checklist_task_link_enabled_ts';
	public const OPTION_LINK_EXISTS = 'checklist_task_link_exists';

	public static function isOn(): bool
	{
		return Feature::isEnabled(self::class);
	}

	public function enabledByDefault(): bool
	{
		return Option::get('tasks', self::OPTION_NAME, 'N') === 'Y';
	}

	protected function onEnable(): void
	{
		self::markEnabled();
	}

	/**
	 * A portal that has never created a link has an empty link table, so every read of it can be skipped. The
	 * mark is permanent on purpose: a lost one hides links that do exist.
	 */
	public static function wasEverUsed(): bool
	{
		return Option::get('tasks', self::OPTION_LINK_EXISTS, 'N') === 'Y';
	}

	public static function markLinkCreated(): void
	{
		if (self::wasEverUsed())
		{
			return;
		}

		Option::set('tasks', self::OPTION_LINK_EXISTS, 'Y');
	}

	public static function getEnabledAtTimestamp(): ?int
	{
		$timestamp = (int)Option::get('tasks', self::OPTION_ENABLED_TS, 0);

		return $timestamp > 0 ? $timestamp : null;
	}

	public static function markEnabled(): void
	{
		if (self::getEnabledAtTimestamp() !== null)
		{
			return;
		}

		Option::set('tasks', self::OPTION_ENABLED_TS, (string)time());
	}
}
