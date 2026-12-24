<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Capability\Modifier;

use Bitrix\AiAssistant\Core\Service\Capability\SkillModifier;
use Bitrix\Landing\Copilot\Manager;
use Bitrix\Main\Loader;

/**
 * Keeps only the selected generation of the landing AI-site create/change skill pairs.
 *
 * Any allowed member of a pair allows its family; the landing mode picks the implementation.
 * The tree is recomputed on every call and is never written back to `allowed_skills`.
 */
class LandingAiSitesModifier implements SkillModifier
{
	private const LANDING_MODULE_ID = 'landing';
	private const MODE_LEGACY = 'legacy';
	private const MODE_MARKUP = 'markup';

	/** Family => skill id of each generation. */
	private const SKILL_PAIRS = [
		[self::MODE_LEGACY => 'landing-create-ai', self::MODE_MARKUP => 'landing-create-markup'],
		[self::MODE_LEGACY => 'landing-change-ai', self::MODE_MARKUP => 'landing-change-markup'],
	];

	public function apply(array $skills): array
	{
		$isAvailable = $this->isLandingAvailable() && $this->isAiSitesAvailable();
		// One snapshot per call: every level of the tree must see the same generation.
		$selectedMode = $isAvailable ? $this->getSelectedMode() : null;

		return $this->replacePairs($skills, $selectedMode);
	}

	/**
	 * @param string|null $selectedMode Null removes both generations of every pair.
	 */
	private function replacePairs(array $skills, ?string $selectedMode): array
	{
		$result = [];
		foreach ($skills as $id => $config)
		{
			if (is_array($config) && isset($config['skills']) && is_array($config['skills']))
			{
				$config['skills'] = $this->replacePairs($config['skills'], $selectedMode);
			}

			$pair = $this->findPair((string)$id);
			if ($pair === null)
			{
				$result[$id] = $config;

				continue;
			}

			if ($selectedMode === null)
			{
				continue;
			}

			$selectedId = $pair[$selectedMode] ?? $pair[self::MODE_LEGACY];
			// The selected member keeps its own config when both generations are allowed.
			if ((string)$id === $selectedId || !array_key_exists($selectedId, $skills))
			{
				$result[$selectedId] = $config;
			}
		}

		return $result;
	}

	/**
	 * @return array<string, string>|null
	 */
	private function findPair(string $skillId): ?array
	{
		foreach (self::SKILL_PAIRS as $pair)
		{
			if (in_array($skillId, $pair, true))
			{
				return $pair;
			}
		}

		return null;
	}

	protected function isLandingAvailable(): bool
	{
		return Loader::includeModule(self::LANDING_MODULE_ID);
	}

	/**
	 * Must be called only after isLandingAvailable(): the landing class is not autoloadable otherwise.
	 *
	 * The modules are updated separately: a landing without Manager::getAiSitesMode() knows only
	 * the legacy generation. The mode is compared with its value, the constant arrived with the method.
	 */
	protected function getSelectedMode(): string
	{
		if (!method_exists(Manager::class, 'getAiSitesMode'))
		{
			return self::MODE_LEGACY;
		}

		return Manager::getAiSitesMode() === self::MODE_MARKUP
			? self::MODE_MARKUP
			: self::MODE_LEGACY
		;
	}

	/**
	 * Must be called only after isLandingAvailable(): the landing class is not autoloadable otherwise.
	 *
	 * A landing without Manager::isAiSitesEnabled() has no AI-sites gate: treated as a closed one.
	 */
	protected function isAiSitesAvailable(): bool
	{
		return method_exists(Manager::class, 'isAiSitesEnabled') && Manager::isAiSitesEnabled();
	}
}
