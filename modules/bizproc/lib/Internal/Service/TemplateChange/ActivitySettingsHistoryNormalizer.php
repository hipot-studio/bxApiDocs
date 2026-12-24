<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\AI\Agent\Generator\AgentConfig\ComplexActivityRules;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDescriptor;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingHiddenValuePolicy;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibilityState;
use Bitrix\Bizproc\Internal\Service\Activity\SettingsVisibilityEvaluator;

final class ActivitySettingsHistoryNormalizer
{
	public function normalize(array $previous, array $next, ActivitySettingDescriptors $descriptors): array
	{
		if ($previous === $next)
		{
			return [$previous, $next];
		}

		$previousBlocks = $this->blockKeys($previous);
		$nextBlocks = $this->blockKeys($next);
		foreach ($nextBlocks as $id => $nextKeys)
		{
			$previousKeys = $previousBlocks[$id] ?? [];
			if (count($nextKeys) !== 1 || count($previousKeys) !== 1)
			{
				continue;
			}

			$previousKey = $previousKeys[0];
			$nextKey = $nextKeys[0];
			$previousBlock = $previous['TEMPLATE'][0]['Children'][$previousKey];
			$nextBlock = $next['TEMPLATE'][0]['Children'][$nextKey];
			if ($previousBlock === $nextBlock)
			{
				continue;
			}

			[$normalizedPrevious, $normalizedNext] = $this->normalizeActivity(
				$previousBlock,
				$nextBlock,
				$descriptors,
				[$this->nameCounts($previousBlock), $this->nameCounts($nextBlock)],
			);
			// written in place, so the blocks are copied once per state, not once per normalized block
			if ($normalizedPrevious !== $previousBlock)
			{
				$previous['TEMPLATE'][0]['Children'][$previousKey] = $normalizedPrevious;
			}
			if ($normalizedNext !== $nextBlock)
			{
				$next['TEMPLATE'][0]['Children'][$nextKey] = $normalizedNext;
			}
		}

		return [$previous, $next];
	}

	private function normalizeActivity(
		array $previous,
		array $next,
		ActivitySettingDescriptors $descriptors,
		array $nameCounts,
	): array
	{
		if ($previous === $next)
		{
			return [$previous, $next];
		}

		$name = $next['Name'] ?? null;
		$type = $next['Type'] ?? null;
		if (!is_string($name) || $name === '' || !is_string($type) || $type === ''
			|| ($previous['Name'] ?? null) !== $name || ($previous['Type'] ?? null) !== $type
			|| ($nameCounts[0][$name] ?? 0) !== 1 || ($nameCounts[1][$name] ?? 0) !== 1)
		{
			return [$previous, $next];
		}

		$properties = $next['Properties'] ?? null;
		if (!is_array($properties) || !is_array($previous['Properties'] ?? null))
		{
			return [$previous, $next];
		}

		// Resolve descendants before removing values that could contain their structure.
		foreach ($this->activityPaths($next) as $path)
		{
			$previousInner = $this->readPath($previous, $path);
			$nextInner = $this->readPath($next, $path);
			if (!is_array($previousInner) || !is_array($nextInner))
			{
				continue;
			}

			[$normalizedPrevious, $normalizedNext] = $this->normalizeActivity(
				$previousInner, $nextInner, $descriptors, $nameCounts,
			);
			if ($normalizedPrevious !== $previousInner)
			{
				$previous = $this->replacePath($previous, $path, $normalizedPrevious);
			}
			if ($normalizedNext !== $nextInner)
			{
				$next = $this->replacePath($next, $path, $normalizedNext);
			}
		}

		if (TemplateChangeDiffBuilder::haveSameOwnSettings($previous, $next))
		{
			return [$previous, $next];
		}

		$settings = $descriptors->get($type);
		$owners = [];
		$evaluator = new SettingsVisibilityEvaluator();
		foreach ($settings as $key => $setting)
		{
			$visibility = $setting->visibility;
			$state = $visibility === null
				? SettingVisibilityState::Unknown
				: $evaluator->evaluate($visibility, $properties)
			;
			$valueKeys = $visibility?->valueKeys ?? [$key];
			if ($state === SettingVisibilityState::Unknown)
			{
				$valueKeys[] = $key;
			}
			// a hidden setting that keeps its value is seen in the history as a visible one
			$isCleared = $state === SettingVisibilityState::Hidden
				&& $visibility->onHidden === SettingHiddenValuePolicy::Clear;
			foreach ($valueKeys as $valueKey)
			{
				$owners[$valueKey] = ($owners[$valueKey] ?? true) && $isCleared;
			}
		}
		foreach ($owners as $valueKey => $hidden)
		{
			if (!$hidden || $valueKey === ComplexActivityRules::PROPERTY)
			{
				continue;
			}

			$path = $this->findSettingPath($properties, $valueKey, $settings)
				?? $this->findSettingPath($previous['Properties'], $valueKey, $settings);
			$isLeftUnchosen = $path !== null
				&& $this->isLeftUnchosen($this->readPath($properties, $path), $settings[$valueKey] ?? null);
			if ($isLeftUnchosen)
			{
				$previous['Properties'] = $this->withoutPath($previous['Properties'], $path);
				$next['Properties'] = $this->withoutPath($next['Properties'], $path);
			}
		}

		return [$previous, $next];
	}

	/**
	 * The place of a setting among the properties of an activity: its own key, or a key inside a set of fields
	 * the history reads as settings of the activity ({@see TemplateChangeDiffBuilder::isFieldsDictionary()}).
	 *
	 * @param array<string, SettingDescriptor> $settings
	 */
	private function findSettingPath(array $properties, string $key, array $settings): ?array
	{
		if (array_key_exists($key, $properties))
		{
			return [$key];
		}

		foreach ($properties as $property => $value)
		{
			$isFieldsDictionary = !isset($settings[$property])
				&& TemplateChangeDiffBuilder::isFieldsDictionary($value, $settings);
			if ($isFieldsDictionary && array_key_exists($key, $value))
			{
				return [$property, $key];
			}
		}

		return null;
	}

	/**
	 * A value a person leaves in a hidden setting without choosing it: nothing, the default of the setting
	 * or the value the setting is cleared to.
	 */
	private function isLeftUnchosen(mixed $value, ?SettingDescriptor $setting): bool
	{
		return TemplateChangeDiffBuilder::isEmptyHistoryValue($value) || $setting?->isUnchosenValue($value) === true;
	}

	private function withoutPath(array $source, array $path): array
	{
		$key = array_shift($path);
		if ($path === [])
		{
			unset($source[$key]);
		}
		elseif (is_array($source[$key] ?? null))
		{
			$source[$key] = $this->withoutPath($source[$key], $path);
		}

		return $source;
	}

	private function blockKeys(array $state): array
	{
		$blocks = $state['TEMPLATE'][0]['Children'] ?? null;
		$keys = [];
		foreach (is_array($blocks) ? $blocks : [] as $key => $block)
		{
			$id = TemplateChangeDiffBuilder::getBlockId($block);
			if ($id !== null)
			{
				$keys[$id][] = $key;
			}
		}

		return $keys;
	}

	private function activityPaths(array $activity): \Generator
	{
		yield from $this->rulePaths($activity);
		yield from $this->childPaths($activity);
	}

	private function rulePaths(array $activity): \Generator
	{
		foreach (ComplexActivityRules::settingExpressionPaths($this->readRules($activity)) as $path)
		{
			yield ['Properties', ComplexActivityRules::PROPERTY, ...$path, 'activityData'];
		}
	}

	private function childPaths(array $activity): \Generator
	{
		$children = $activity['Children'] ?? null;
		foreach (is_array($children) ? $children : [] as $key => $child)
		{
			if (is_array($child))
			{
				yield ['Children', $key];
			}
		}
	}

	private function readRules(array $activity): mixed
	{
		return $activity['Properties'][ComplexActivityRules::PROPERTY] ?? null;
	}

	/**
	 * The designer copies the activities of the rules into Children, so an activity with rules is counted
	 * by its rules alone.
	 */
	private function nameCounts(array $activity): array
	{
		$counts = [];
		$name = $activity['Name'] ?? null;
		if (is_string($name))
		{
			$counts[$name] = 1;
		}
		$paths = \CBPHelper::isEmptyValue($this->readRules($activity))
			? $this->childPaths($activity)
			: $this->rulePaths($activity);
		foreach ($paths as $path)
		{
			$inner = $this->readPath($activity, $path);
			foreach (is_array($inner) ? $this->nameCounts($inner) : [] as $innerName => $count)
			{
				$counts[$innerName] = ($counts[$innerName] ?? 0) + $count;
			}
		}

		return $counts;
	}

	private function readPath(array $source, array $path): mixed
	{
		foreach ($path as $key)
		{
			if (!is_array($source) || !array_key_exists($key, $source))
			{
				return null;
			}
			$source = $source[$key];
		}

		return $source;
	}

	private function replacePath(array $source, array $path, array $value): array
	{
		$key = array_shift($path);
		$source[$key] = $path === [] ? $value : $this->replacePath($source[$key], $path, $value);

		return $source;
	}
}
