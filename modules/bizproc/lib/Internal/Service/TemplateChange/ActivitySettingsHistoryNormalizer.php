<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\AI\Agent\Generator\AgentConfig\ComplexActivityRules;
use Bitrix\Bizproc\Internal\Config\SettingsVisibility;
use Bitrix\Bizproc\Internal\Service\Activity\SettingsVisibilityEvaluator;

final class ActivitySettingsHistoryNormalizer
{
	public function normalize(array $previous, array $next, ActivitySettingDescriptors $descriptors): array
	{
		if (!SettingsVisibility::isEnabled())
		{
			return [$previous, $next];
		}
		if ($previous === $next)
		{
			return [$previous, $next];
		}

		$previousBlocks = $this->blockPaths($previous);
		$nextBlocks = $this->blockPaths($next);
		foreach ($nextBlocks as $id => $nextPaths)
		{
			$previousPaths = $previousBlocks[$id] ?? [];
			if (count($nextPaths) !== 1 || count($previousPaths) !== 1)
			{
				continue;
			}

			$previousPath = $previousPaths[0];
			$nextPath = $nextPaths[0];
			$previousBlock = $this->readPath($previous, $previousPath);
			$nextBlock = $this->readPath($next, $nextPath);
			if ($previousBlock === $nextBlock)
			{
				continue;
			}

			[$previousBlock, $nextBlock] = $this->normalizeActivity(
				$previousBlock,
				$nextBlock,
				$descriptors,
				[$this->nameCounts($previousBlock), $this->nameCounts($nextBlock)],
			);
			$previous = $this->replacePath($previous, $previousPath, $previousBlock);
			$next = $this->replacePath($next, $nextPath, $nextBlock);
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

			[$previousInner, $nextInner] = $this->normalizeActivity(
				$previousInner, $nextInner, $descriptors, $nameCounts,
			);
			$previous = $this->replacePath($previous, $path, $previousInner);
			$next = $this->replacePath($next, $path, $nextInner);
		}

		if (TemplateChangeDiffBuilder::haveSameOwnSettings($previous, $next))
		{
			return [$previous, $next];
		}

		$owners = [];
		$evaluator = new SettingsVisibilityEvaluator();
		foreach ($descriptors->get($type) as $key => $descriptor)
		{
			$visibility = $descriptor['visibility'] ?? null;
			$state = is_array($visibility) ? $evaluator->evaluate($visibility, $properties) : 'unknown';
			$hidden = $state === 'hidden' && ($visibility['History'] ?? null) === true;
			$valueKeys = is_array($visibility) && array_key_exists('ValueKeys', $visibility)
				? $visibility['ValueKeys'] : [$key];
			$valueKeys = is_array($valueKeys) ? $valueKeys : [$key, $valueKeys];
			if ($state === 'unknown')
			{
				$valueKeys[] = $key;
			}
			foreach ($valueKeys as $valueKey)
			{
				if (is_string($valueKey))
				{
					$owners[$valueKey] = ($owners[$valueKey] ?? true) && $hidden;
				}
			}
		}
		foreach ($owners as $valueKey => $hidden)
		{
			if ($hidden && $valueKey !== ComplexActivityRules::PROPERTY
				&& TemplateChangeDiffBuilder::isEmptyHistoryValue($previous['Properties'][$valueKey] ?? null)
				&& TemplateChangeDiffBuilder::isEmptyHistoryValue($next['Properties'][$valueKey] ?? null))
			{
				unset($previous['Properties'][$valueKey], $next['Properties'][$valueKey]);
			}
		}

		return [$previous, $next];
	}

	private function blockPaths(array $state): array
	{
		$blocks = $state['TEMPLATE'][0]['Children'] ?? null;
		$paths = [];
		foreach (is_array($blocks) ? $blocks : [] as $key => $block)
		{
			$id = TemplateChangeDiffBuilder::getBlockId($block);
			if ($id !== null)
			{
				$paths[$id][] = ['TEMPLATE', 0, 'Children', $key];
			}
		}

		return $paths;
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
