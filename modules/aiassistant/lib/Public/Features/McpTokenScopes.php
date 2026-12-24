<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Public\Features;

use Bitrix\AI\Analytics\ReleaseTrackedFlag;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * Rollout flag of the scoped issue of cloud MCP tokens: with it off the portal stays on the
 * legacy ten-day token.
 *
 * It replaces the option aiassistant:enable_mcp_token_scopes; the option was never turned on by
 * clients, so the updater only removes it without carrying anything into the flag.
 *
 * The release date keeps reaching analytics through the identifier the option name used to
 * produce, so the rollout keeps the same marker in the metric after the move. FeatureManager
 * answers TRUE for a flag class it cannot resolve, which for a gate that ships disabled would
 * open the feature - the gates therefore ask through class_exists() first. The guard covers a
 * portal where the file of this class is not deployed yet; the parent itself is guaranteed by
 * the aiassistant dependency on ai.
 */
final class McpTokenScopes extends ReleaseTrackedFlag
{
	protected function getReleaseId(): string
	{
		return 'enableMcpTokenScopes';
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
