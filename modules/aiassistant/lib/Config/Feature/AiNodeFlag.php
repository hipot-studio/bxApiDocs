<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config\Feature;

use Bitrix\AI\Analytics\ReleaseTrackedFlag;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * Release flag of the AI node.
 *
 * The identifier repeats the one the option name `node_enabled` used to produce, so the rollout
 * keeps the same marker in the metric after the move from the option to the package flag.
 */
final class AiNodeFlag extends ReleaseTrackedFlag
{
	protected function getReleaseId(): string
	{
		return 'nodeEnabled';
	}

	public function enabledByDefault(): bool
	{
		return false;
	}

	public function getRequirements(): array
	{
		return [
			static fn (Context $context): bool => Loader::includeModule('aiassistant'),
		];
	}
}
