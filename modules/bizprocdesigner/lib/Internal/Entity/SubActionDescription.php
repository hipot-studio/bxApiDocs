<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Entity;

use Bitrix\Bizproc\Internal\Entity\Activity\Result\ActivityAiDescriptionResult;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingCollection;

/**
 * The description of a complex-node sub-action in one effective document type: the settings schema the agent may
 * write and the names a sub-step may carry beside it.
 *
 * Built from the same domain description ordinary nodes get
 * ({@see \Bitrix\Bizproc\Service\AiDescription::getActivityDescription}) and used by reverse validation only - it
 * is never serialised into a catalog answer, which is why it is not Arrayable.
 *
 * @param SettingCollection $settingsSchema typed settings schema of the sub-action; an empty collection is valid -
 *     an HTML-only sub-action, or one that cannot be described in the environment.
 * @param list<string> $skippedSettings names the description could not express plus the names the activity
 *     declares as carried from the published template - the union an ordinary block judges a name by
 *     ({@see BlockTypeDetail::$skippedSettings} and {@see BlockTypeDetail::$carriedSettings}).
 */
final class SubActionDescription
{
	public function __construct(
		public readonly SettingCollection $settingsSchema = new SettingCollection(),
		public readonly array $skippedSettings = [],
	)
	{
	}

	public static function empty(): self
	{
		return new self();
	}

	public static function fromResult(ActivityAiDescriptionResult $result): self
	{
		return new self(
			settingsSchema: $result->settings,
			skippedSettings: array_values(array_unique(
				array_merge($result->skippedSettings, $result->carriedSettings),
			)),
		);
	}
}
