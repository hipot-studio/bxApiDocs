<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Capability;

use Bitrix\Main\Config\Option;

/**
 * One-shot migration: on portals upgraded from versions before the
 * `featureFlags.skills` release the `allowed_skills` option is empty. Without
 * seeding, `SkillsResolver` returns an empty tree and Marta receives no
 * skills at all until an admin manually saves the JSON in the admin panel.
 *
 * The default tree from the contract (knowledge-base-search, web-search,
 * contextual-status) is seeded only when the option is actually missing —
 * an explicit `{}` set by the admin is respected and not overwritten.
 */
final class SkillsSeeder
{
	private const MODULE_ID = 'aiassistant';
	private const SEED_MARKER = 'allowed_skills_seeded';
	private const SCHEDULED_TASKS_SKILL = 'scheduled-tasks-rest-wrapper';
	private const DEFAULT_JSON = '{"knowledge-base-search":{},"web-search":{},"contextual-status":{},"scheduled-tasks-rest-wrapper":{}}';

	public static function seedDefaultsIfMissing(): void
	{
		if (Option::get(self::MODULE_ID, self::SEED_MARKER) === 'Y')
		{
			return;
		}

		$existing = Option::get(self::MODULE_ID, SkillsResolver::OPTION_NAME, null);
		if ($existing === null || $existing === '')
		{
			Option::set(self::MODULE_ID, SkillsResolver::OPTION_NAME, self::DEFAULT_JSON);
		}

		Option::set(self::MODULE_ID, self::SEED_MARKER, 'Y');
	}

	public static function enableScheduledTasksIfConfigured(): void
	{
		$existing = (string)Option::get(self::MODULE_ID, SkillsResolver::OPTION_NAME, '');
		$updated = self::appendSkillToConfiguration($existing, self::SCHEDULED_TASKS_SKILL);
		if ($updated !== null)
		{
			Option::set(self::MODULE_ID, SkillsResolver::OPTION_NAME, $updated);
		}
	}

	public static function appendSkillToConfiguration(string $configuration, string $skillId): ?string
	{
		if ($configuration === '' || $skillId === '')
		{
			return null;
		}

		try
		{
			$decoded = json_decode($configuration, flags: JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return null;
		}

		if (!$decoded instanceof \stdClass)
		{
			return null;
		}

		$skills = get_object_vars($decoded);
		if ($skills === [] || array_key_exists($skillId, $skills))
		{
			return null;
		}

		$decoded->{$skillId} = new \stdClass();

		return json_encode(
			$decoded,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
		);
	}
}
