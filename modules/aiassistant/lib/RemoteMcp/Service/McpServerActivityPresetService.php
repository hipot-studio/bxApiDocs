<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\RemoteMcp\Repository\McpServerPresetRepository;

class McpServerActivityPresetService
{
	private const EXTERNAL_MCP_NODE_PRESET_LIMIT = 20;
	private const DEFAULT_NODE_ICON = '/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/templates/.default/assets/b.png';

	private ?array $externalMcpNodePresets = null;

	public function __construct(
		private readonly McpServerPresetRepository $presetRepository,
		private readonly McpServerActivityPresetCache $presetCache,
	)
	{
	}

	public function getExternalMcpNodePresets(): array
	{
		if ($this->externalMcpNodePresets !== null)
		{
			return $this->externalMcpNodePresets;
		}

		$this->externalMcpNodePresets = $this->presetCache->get(
			fn(): array => $this->loadExternalMcpNodePresets(),
		);

		return $this->externalMcpNodePresets;
	}

	public function clearExternalMcpNodePresetsCache(): void
	{
		$this->externalMcpNodePresets = null;
		$this->presetCache->clean();
	}

	private function loadExternalMcpNodePresets(): array
	{
		$presets = [];
		foreach ($this->presetRepository->getActiveServersForPresets(self::EXTERNAL_MCP_NODE_PRESET_LIMIT) as $server)
		{
			$serverId = (int)$server['ID'];

			$presets[] = [
				'ID' => $serverId,
				'NAME' => $server['NAME'],
				'NODE_ICON' => $this->getNodeIcon($server['ICON_URL'] ?? null),
				'DESCRIPTION' => $server['DESCRIPTION'] ?? '',
				'PROPERTIES' => [
					'toolServerId' => $serverId,
				],
			];
		}

		return $presets;
	}

	private function getNodeIcon(?string $iconUrl): string
	{
		return $iconUrl ?: self::DEFAULT_NODE_ICON;
	}
}
