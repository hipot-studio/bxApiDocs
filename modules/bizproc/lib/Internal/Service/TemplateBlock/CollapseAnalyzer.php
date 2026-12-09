<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Activity\ReturnPropertiesResolver;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class CollapseAnalyzer
{
	public const USAGE_NAME_LENGTH = 20;

	/** @param ?\Closure(string): bool $hasDataViews Checks bindings in the caller's trusted template. */
	public function __construct(private readonly ?\Closure $hasDataViews = null)
	{}

	public function analyze(array $blocks, array $connections, array $selectedIds): Result
	{
		$result = new Result();
		$selected = array_fill_keys($selectedIds, true);
		$byId = array_column($blocks, null, 'id');
		if ($selected === [] || array_diff_key($selected, $byId) !== [])
		{
			return $this->refuse($result, 'Empty', $selectedIds);
		}

		$activities = [];
		$owners = [];
		foreach ($blocks as $block)
		{
			if (
				!is_array($block['activity'] ?? null)
				|| ($block['activity']['Name'] ?? null) !== $block['id']
				|| !is_string($block['activity']['Type'] ?? null)
			)
			{
				return $this->refuse($result, 'UnresolvedReference', [(string)$block['id']]);
			}
			$this->collectActivities($block['activity'] ?? [], (string)$block['id'], $activities, $owners);
		}
		foreach ($activities as $name => $activity)
		{
			$id = $owners[$name];
			if (!isset($selected[$id]))
			{
				continue;
			}
			$code = $this->unsupportedActivity($activity, $byId[$id]);
			if ($code !== null)
			{
				return $this->refuse($result, $code, [$id]);
			}
			if (!TemplateBlockNames::fits(str_repeat('A', self::USAGE_NAME_LENGTH) . '_' . $name))
			{
				return $this->refuse($result, 'NameTooLong', [$id]);
			}
			if ($this->hasDataViews !== null && ($this->hasDataViews)($name))
			{
				return $this->refuse($result, 'DataView', [$id]);
			}
		}

		$edges = [];
		$fanouts = [];
		$exits = [];
		foreach ($connections as $connection)
		{
			$from = (string)($connection['sourceBlockId'] ?? '');
			$to = (string)($connection['targetBlockId'] ?? '');
			$fromSelected = isset($selected[$from]);
			$toSelected = isset($selected[$to]);
			if (($fromSelected || $toSelected) && !isset($byId[$from], $byId[$to]))
			{
				return $this->refuse($result, 'UnresolvedReference', [$fromSelected ? $from : $to]);
			}
			$control = preg_match('/^o[0-9]+$/D', (string)($connection['sourcePortId'] ?? '')) === 1
				&& preg_match('/^i[0-9]+$/D', (string)($connection['targetPortId'] ?? '')) === 1;
			if (!$control)
			{
				if ($fromSelected !== $toSelected)
				{
					return $this->refuse($result, 'AuxAcrossBoundary', [$fromSelected ? $from : $to]);
				}

				continue;
			}
			$edges[$from][] = $to;
			if ($fromSelected)
			{
				$source = $from . ':' . $connection['sourcePortId'];
				$fanouts[$source][] = $to;
				if (!$toSelected)
				{
					$exits[$from][$source] = true;
				}
			}
		}
		// Paths may leave a selection, but must never enter it again through a missing node.
		foreach (array_keys($selected) as $id)
		{
			foreach ($edges[$id] ?? [] as $next)
			{
				if (!isset($selected[$next]) && $this->reachesSelection($next, $edges, $selected))
				{
					return $this->refuse($result, 'Hole', $selectedIds);
				}
			}
		}
		foreach ($fanouts as $source => $targets)
		{
			if (count(array_unique($targets)) < 2)
			{
				continue;
			}
			$reachable = [];
			foreach ($targets as $target)
			{
				if (isset($selected[$target]))
				{
					$reachable += $this->reachableExits($target, $edges, $selected, $exits);
				}
				else
				{
					$reachable[$source] = true;
				}
			}
			if (count($reachable) > 1)
			{
				return $this->refuse($result, 'ForkToDifferentExits', $selectedIds);
			}
		}

		$references = ['inputs' => [], 'outputs' => []];
		$rewriter = new ReferenceRewriter();
		foreach ($activities as $name => $activity)
		{
			$isSelected = isset($selected[$owners[$name]]);
			unset($activity['Children']);
			foreach ($rewriter->collectTemplateBlockFieldReferences([$activity]) as $entry)
			{
				$source = SourceType::getObjectSourceType($entry['object'], $entry['field']);
				if (($source[0] ?? null) !== SourceType::Activity)
				{
					continue;
				}
				$targetSelected = isset($selected[$owners[$entry['object']] ?? '']);
				if (!$isSelected && !$targetSelected)
				{
					continue;
				}
				$reference = $entry['object'] . ':' . $entry['field'];
				if (!isset($activities[$entry['object']]))
				{
					return $this->refuse($result, 'UnresolvedReference', [$owners[$name]], 'Activity missing: ' . $reference);
				}
				if ($isSelected === $targetSelected)
				{
					continue;
				}
				$descriptor = $this->resolveField($activities[$entry['object']], $entry['field']);
				if ($descriptor === null)
				{
					return $this->refuse($result, 'UnresolvedReference', [$owners[$name]], 'Return field missing: ' . $reference);
				}
				$key = $isSelected ? 'inputs' : 'outputs';
				$field = (string)$source[2];
				$references[$key][$entry['object'] . ':' . $field] = [
					'object' => $entry['object'], 'field' => $field, 'descriptor' => $descriptor,
				];
			}
			$problem = $this->scanValue(
				$rewriter->withoutTemplateBlockFieldReferences([$activity])[0]['Properties'] ?? [],
				$isSelected, $activities, $owners, $selected, $references,
			);
			if ($problem !== null)
			{
				return $this->refuse($result, 'UnresolvedReference', [$owners[$name]], $problem);
			}
		}
		$identityMap = array_combine(array_keys($activities), array_keys($activities));
		$checked = $rewriter->rewriteTemplateBlock(
			array_map(static fn(array $block): array => $block['activity'], array_intersect_key($byId, $selected)),
			[], $identityMap,
		);
		foreach ($checked['unresolved'] as $entry)
		{
			if (preg_match(\CBPActivity::ValuePattern, $entry['reference']) !== 1)
			{
				return $this->refuse($result, 'UnresolvedReference', $selectedIds, $entry['reference']);
			}
		}
		$result->setData(['references' => $references]);

		return $result;
	}

	private function unsupportedActivity(array $activity, array $block): ?string
	{
		$type = strtolower((string)($activity['Type'] ?? ''));
		if (($block['type'] ?? '') === 'trigger' || \CBPRuntime::getRuntime()->isTriggerActivity($type))
		{
			return 'Trigger';
		}

		return match (true)
		{
			$type === 'nodesubworkflowactivity' => 'NestedBlock',
			$type === 'mergeflownode' => 'Merge',
			$type === 'poolnode', ($block['type'] ?? '') === 'pool' => 'Pool',
			($block['type'] ?? '') === 'frame' => 'Frame',
			in_array($type, ['statenode', 'setstatenode'], true) => 'State',
			default => null,
		};
	}

	private function collectActivities(array $activity, string $id, array &$activities, array &$owners): void
	{
		$name = (string)($activity['Name'] ?? '');
		if ($name !== '')
		{
			$activities[$name] = $activity;
			$owners[$name] = $id;
		}
		foreach ($activity['Children'] ?? [] as $child)
		{
			$this->collectActivities($child, $id, $activities, $owners);
		}
	}

	private function reachesSelection(string $start, array $edges, array $selected): bool
	{
		$queue = [$start];
		$visited = [];
		while ($queue !== [])
		{
			$id = array_pop($queue);
			if (isset($visited[$id]))
			{
				continue;
			}
			if (isset($selected[$id]))
			{
				return true;
			}
			$visited[$id] = true;
			array_push($queue, ...($edges[$id] ?? []));
		}

		return false;
	}

	private function reachableExits(string $start, array $edges, array $selected, array $exits): array
	{
		$queue = [$start];
		$visited = [];
		$found = [];
		while ($queue !== [])
		{
			$id = array_pop($queue);
			if (!isset($selected[$id]) || isset($visited[$id]))
			{
				continue;
			}
			$visited[$id] = true;
			$found += $exits[$id] ?? [];
			array_push($queue, ...($edges[$id] ?? []));
		}

		return $found;
	}

	private function scanValue(
		mixed $value,
		bool $isSelected,
		array $activities,
		array $owners,
		array $selected,
		array &$references,
		bool $identity = false,
	): ?string
	{
		if (is_array($value))
		{
			// Materialization keeps names outside the selection, so only a literal pair held inside stays valid.
			$hasLiteralPair = $isSelected
				&& is_string($value['object'] ?? null)
				&& (is_string($value['field'] ?? null) || is_string($value['fieldId'] ?? null))
			;
			if (array_is_list($value) && count($value) === 2 && is_string($value[0]))
			{
				$source = SourceType::getObjectSourceType($value[0], '');
				$knownSource = ($source[0] ?? SourceType::Activity) !== SourceType::Activity
					|| $value[0] === 'Activity' || isset($activities[$value[0]]);
				if ($knownSource && ($isSelected || isset($selected[$owners[$value[0]] ?? ''])))
				{
					return 'Unsupported tuple: ' . $value[0];
				}
			}
			foreach ($value as $key => $item)
			{
				$isIdentity = is_string($key)
					? in_array(strtolower($key), ['id', 'name'], true)
						|| ($hasLiteralPair && in_array($key, ['object', 'field', 'fieldId'], true))
					: $identity
				;
				$problem = is_string($key)
					? $this->scanValue($key, $isSelected, $activities, $owners, $selected, $references, $identity)
					: null;
				$problem ??= $this->scanValue(
					$item, $isSelected, $activities, $owners, $selected, $references,
					$isIdentity,
				);
				if ($problem !== null)
				{
					return $problem;
				}
			}

			return null;
		}
		if (!is_string($value))
		{
			return null;
		}
		$head = explode(':', $value, 2)[0];
		if (!$identity && isset($activities[$head]) && $isSelected !== isset($selected[$owners[$head]]))
		{
			return 'Unsupported activity reference: ' . $value;
		}
		$problem = null;
		$rest = preg_replace_callback(
			\CBPActivity::ValueInlinePattern,
			function (array $match) use ($isSelected, $activities, $owners, $selected, &$references, &$problem): string {
				$source = SourceType::getObjectSourceType($match['object'], $match['field']);
				if (($source[0] ?? null) !== SourceType::Activity)
				{
					return '';
				}
				$targetSelected = isset($selected[$owners[$match['object']] ?? '']);
				if (!$isSelected && !$targetSelected)
				{
					return '';
				}
				if (!isset($activities[$match['object']]))
				{
					$problem = 'Activity missing: ' . $match[0];

					return '';
				}
				if ($isSelected === $targetSelected)
				{
					return '';
				}
				$descriptor = $this->resolveField($activities[$match['object']], $match['field']);
				if ($descriptor === null)
				{
					$problem = 'Return field missing: ' . $match[0];

					return '';
				}
				$key = $isSelected ? 'inputs' : 'outputs';
				$field = (string)$source[2];
				$references[$key][$match['object'] . ':' . $field] = [
					'object' => $match['object'], 'field' => $field, 'descriptor' => $descriptor,
				];

				return '';
			},
			$value,
		);
		$rest = str_replace('{{=', '', $rest ?? $value);
		if (str_contains($rest, '{='))
		{
			if ($isSelected)
			{
				return 'Unsupported expression: ' . $value;
			}
			foreach ($owners as $name => $id)
			{
				if (isset($selected[$id]) && preg_match('/\{=\s*' . preg_quote($name, '/') . '\s*:/', $rest))
				{
					return 'Unsupported expression: ' . $value;
				}
			}
		}

		return $problem;
	}

	private function resolveField(array $activity, string $field): ?array
	{
		$source = SourceType::getObjectSourceType((string)$activity['Name'], $field);
		$baseField = (string)($source[2] ?? $field);
		foreach (ReturnPropertiesResolver::resolve($activity) as $descriptor)
		{
			if (($descriptor['Id'] ?? '') === $baseField && is_string($descriptor['Type'] ?? null))
			{
				unset($descriptor['Id'], $descriptor['Source']);
				$descriptor['Name'] ??= $field;

				return $descriptor;
			}
		}

		return null;
	}

	private function refuse(Result $result, string $code, array $ids, string $reference = ''): Result
	{
		$result->addError(new Error(
			Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_COLLAPSE_' . strtoupper($code)) ?? $code,
			$code,
			['blockIds' => array_values(array_unique($ids)), 'reference' => $reference],
		));

		return $result;
	}
}
