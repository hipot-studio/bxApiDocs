<?php

namespace Bitrix\CallMobile\Integration\Call;

use Bitrix\Call\Integration\AI\CallAISettings;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * CoPilot and Follow-Up names for the mobile phrases, taken from the call module only.
 *
 * Without call, or with a call module that knows no West renaming, the phrases keep their
 * previous versions: the renaming flag is enabled only after all modules are updated.
 */
final class CopilotNaming
{
	private const DEFAULT_COPILOT_NAME = 'CoPilot';

	public function __construct(
		public readonly string $copilotName,
		public readonly string $followUpName,
		public readonly bool $isWestRenamed,
	)
	{
	}

	public static function fromCall(): self
	{
		if (!Loader::includeModule('call') || !class_exists(CallAISettings::class))
		{
			return new self(self::DEFAULT_COPILOT_NAME, self::DEFAULT_COPILOT_NAME . ' Follow-Up', false);
		}

		$copilotName = CallAISettings::getCopilotName();

		return new self(
			$copilotName,
			method_exists(CallAISettings::class, 'getFollowUpName')
				? CallAISettings::getFollowUpName()
				: $copilotName . ' Follow-Up',
			method_exists(CallAISettings::class, 'isWestRenamed') && CallAISettings::isWestRenamed(),
		);
	}

	/**
	 * Returns the West phrase when the renaming is on, otherwise its previous version.
	 *
	 * @param array<string, string> $replace
	 */
	public function phrase(string $westCode, string $previousCode, array $replace = []): ?string
	{
		return Loc::getMessage($this->isWestRenamed ? $westCode : $previousCode, $replace);
	}
}
