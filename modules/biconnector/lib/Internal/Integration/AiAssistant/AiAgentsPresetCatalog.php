<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Fixed catalog of the presets of the section: one list, each preset applied in the agents it names.
 *
 * BitrixGPT opens a chat with the preset prompt, Cowork runs the prompt in its app,
 * the external agent gets the prompt to paste into its own AI client.
 */
final class AiAgentsPresetCatalog
{
	public const AGENT_BITRIX_GPT = 'bitrixgpt';
	public const AGENT_COWORK = 'cowork';
	public const AGENT_EXTERNAL = 'external';

	public const AGENTS = [self::AGENT_BITRIX_GPT, self::AGENT_COWORK, self::AGENT_EXTERNAL];

	/** BitrixGPT opened without a preset: an empty chat. */
	public const NEW_CHAT_ID = 'new_chat';

	/** The section opens on the first presets; the rest wait under «More presets». */
	public const SHOWN_FIRST = 4;

	private const PRESETS = [
		[
			'id' => 'dashboard_digest',
			'code' => 'DASHBOARD_DIGEST',
			'icon' => 's-idea-lamp',
			'agents' => [self::AGENT_BITRIX_GPT, self::AGENT_COWORK, self::AGENT_EXTERNAL],
		],
		[
			'id' => 'ask_data',
			'code' => 'ASK_DATA',
			'icon' => 's-question',
			'agents' => [self::AGENT_BITRIX_GPT, self::AGENT_COWORK, self::AGENT_EXTERNAL],
		],
		[
			'id' => 'team_meeting_report',
			'code' => 'TEAM_MEETING_REPORT',
			'icon' => 's-group',
			'agents' => [self::AGENT_BITRIX_GPT, self::AGENT_COWORK, self::AGENT_EXTERNAL],
		],
		[
			'id' => 'monday_digest',
			'code' => 'MONDAY_DIGEST',
			'icon' => 's-calendar',
			'agents' => [self::AGENT_BITRIX_GPT, self::AGENT_COWORK],
		],
		[
			'id' => 'sales_drop',
			'code' => 'SALES_DROP',
			'icon' => 's-trend-down',
			'agents' => [self::AGENT_BITRIX_GPT, self::AGENT_COWORK, self::AGENT_EXTERNAL],
		],
		[
			'id' => 'connect_sources',
			'code' => 'CONNECT_SOURCES',
			'icon' => 's-connection',
			'agents' => [self::AGENT_COWORK, self::AGENT_EXTERNAL],
		],
		[
			'id' => 'vibecode_app',
			'code' => 'VIBECODE_APP',
			'icon' => 's-apps',
			'agents' => [self::AGENT_COWORK],
		],
	];

	/**
	 * Agents the section offers: without the module of Cowork its buttons would lead nowhere.
	 *
	 * @return string[]
	 */
	public static function getAgents(bool $hasCowork): array
	{
		return $hasCowork ? self::AGENTS : array_values(array_diff(self::AGENTS, [self::AGENT_COWORK]));
	}

	/**
	 * Presets applied in the given agents; a preset left without any of them is dropped.
	 *
	 * @param string[] $agents
	 * @return array<int, array{id: string, icon: string, agents: string[], title: string, description: string, prompt: string}>
	 */
	public static function getPresets(array $agents = self::AGENTS): array
	{
		$presets = [];
		foreach (self::PRESETS as $preset)
		{
			$preset['agents'] = array_values(array_intersect($preset['agents'], $agents));
			if ($preset['agents'] !== [])
			{
				$presets[] = $preset;
			}
		}

		return array_map(
			static fn(array $preset): array => [
				'id' => $preset['id'],
				'icon' => $preset['icon'],
				'agents' => $preset['agents'],
				'title' => (string)Loc::getMessage('BICONNECTOR_AI_AGENTS_PRESET_' . $preset['code'] . '_TITLE'),
				'description' => (string)Loc::getMessage('BICONNECTOR_AI_AGENTS_PRESET_' . $preset['code'] . '_DESCRIPTION'),
				'prompt' => (string)Loc::getMessage('BICONNECTOR_AI_AGENTS_PRESET_' . $preset['code'] . '_PROMPT'),
			],
			$presets,
		);
	}

	/**
	 * Cards BitrixGPT launches: the presets applied in it and the empty chat opened without a preset.
	 *
	 * @return array<int, array{id: string, title: string, prompt: string}>
	 */
	public static function getChatCards(): array
	{
		$cards = [[
			'id' => self::NEW_CHAT_ID,
			'title' => (string)Loc::getMessage('BICONNECTOR_AI_AGENTS_PRESET_NEW_CHAT_TITLE'),
			'prompt' => '',
		]];

		foreach (self::getPresets() as $preset)
		{
			if (in_array(self::AGENT_BITRIX_GPT, $preset['agents'], true))
			{
				$cards[] = ['id' => $preset['id'], 'title' => $preset['title'], 'prompt' => $preset['prompt']];
			}
		}

		return $cards;
	}
}
