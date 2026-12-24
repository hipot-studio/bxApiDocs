<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

/**
 * Activity that names its settings for the history of a template only.
 * A key named for the history is taken from here as a whole, even if the activity has a properties map.
 */
interface HistorySettingTitlesProvider
{
	/**
	 * @return array<string, string|array{Name: string, Type?: string, Options?: array}> title, or a passport
	 *     telling how to read the value, by the key of a property
	 */
	public static function getHistorySettingTitles(): array;
}
