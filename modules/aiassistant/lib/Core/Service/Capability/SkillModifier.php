<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Capability;

interface SkillModifier
{
	/**
	 * Receives a skills tree in `featureFlags.skills` shape and returns a
	 * modified copy. Each node has the shape `[ 'skills' => [...] ]`.
	 */
	public function apply(array $skills): array;
}
