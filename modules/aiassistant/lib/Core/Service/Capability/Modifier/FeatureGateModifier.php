<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Capability\Modifier;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Service\Capability\SkillModifier;

final class FeatureGateModifier implements SkillModifier
{
	private const SCHEDULED_TASKS_SKILL = 'scheduled-tasks-rest-wrapper';

	public function __construct(private readonly ?Feature $feature = null)
	{
	}

	public function apply(array $skills): array
	{
		if ($this->getFeature()->isScheduledTasksEnabled())
		{
			return $skills;
		}

		return $this->removeSkill($skills, self::SCHEDULED_TASKS_SKILL);
	}

	private function removeSkill(array $skills, string $skillId): array
	{
		unset($skills[$skillId]);
		foreach ($skills as &$config)
		{
			if (is_array($config) && isset($config['skills']) && is_array($config['skills']))
			{
				$config['skills'] = $this->removeSkill($config['skills'], $skillId);
			}
		}
		unset($config);

		return $skills;
	}

	private function getFeature(): Feature
	{
		return $this->feature ?? Feature::getInstance();
	}
}
