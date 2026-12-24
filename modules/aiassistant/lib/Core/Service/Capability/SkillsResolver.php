<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Capability;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

/**
 * Resolves the skills tree sent in `featureFlags.skills` of the Marta request.
 *
 * The source of truth is JSON stored in the `aiassistant.allowed_skills` option,
 * shaped exactly like Marta expects: `Record<skillId, { skills?: Record<...> }>`.
 * The tree is piped through a chain of modifiers (see SkillModifier) — that is
 * the extension point for plan/feature-gate filtering without redeploying the
 * skill list.
 */
class SkillsResolver
{
	public const OPTION_NAME = 'allowed_skills';
	private const MODULE_ID = 'aiassistant';

	/** @var SkillModifier[] */
	private array $modifiers;

	/**
	 * @param SkillModifier[] $modifiers
	 */
	public function __construct(array $modifiers = [])
	{
		$this->modifiers = $modifiers;
	}

	public function resolve(): array
	{
		$tree = $this->loadFromOption();

		foreach ($this->modifiers as $modifier)
		{
			$tree = $modifier->apply($tree);
		}

		return $tree;
	}

	private function loadFromOption(): array
	{
		$raw = $this->readOption();
		if ($raw === '' || $raw === null)
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($raw);
		}
		catch (ArgumentException)
		{
			return [];
		}

		if (!is_array($decoded))
		{
			return [];
		}

		return self::normalize($decoded);
	}

	/**
	 * Structural normalization: id is a non-empty string, value is an
	 * associative array, nested `skills` is an associative array too. Anything
	 * else is silently dropped per §2 of the Marta contract.
	 *
	 * @param array<mixed> $tree
	 * @return array<string, array<string, mixed>>
	 */
	public static function normalize(array $tree): array
	{
		$result = [];
		foreach ($tree as $id => $config)
		{
			if (!is_string($id) || $id === '')
			{
				continue;
			}
			if (!is_array($config))
			{
				continue;
			}
			if ($config !== [] && array_is_list($config))
			{
				continue;
			}

			$node = [];
			if (isset($config['skills']) && is_array($config['skills']))
			{
				$node['skills'] = self::normalize($config['skills']);
			}

			$result[$id] = $node;
		}

		return $result;
	}

	protected function readOption(): string
	{
		return (string)Option::get(self::MODULE_ID, self::OPTION_NAME, '');
	}

	/**
	 * Looks up a skill id in the tree recursively (including sub-skills of
	 * subagents). Used for derived flags such as `webSearch`, so the payload
	 * stays consistent when a skill is nested inside `skills`.
	 *
	 * @param array<string, mixed> $tree
	 */
	public static function hasSkill(array $tree, string $id): bool
	{
		if (array_key_exists($id, $tree))
		{
			return true;
		}

		foreach ($tree as $config)
		{
			if (
				is_array($config)
				&& isset($config['skills'])
				&& is_array($config['skills'])
				&& self::hasSkill($config['skills'], $id)
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Converts the skills tree into a form that serializes to JSON objects.
	 * An empty PHP array is ambiguous (json_encode emits `[]`), while the
	 * Marta contract expects `{}` for a skill without sub-skills. Empty
	 * associative arrays are recursively replaced with stdClass.
	 *
	 * @param array<string, mixed> $tree
	 * @return \stdClass|array<string, \stdClass|array<string, mixed>>
	 */
	public static function toWireFormat(array $tree)
	{
		if ($tree === [])
		{
			return new \stdClass();
		}

		$result = [];
		foreach ($tree as $id => $config)
		{
			$result[$id] = is_array($config) ? self::toWireFormat($config) : $config;
		}

		return $result;
	}
}
