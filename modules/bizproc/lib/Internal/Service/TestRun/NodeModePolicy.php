<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\Activity\Enum\ActivityNodeType;
use Bitrix\Bizproc\Activity\Enum\ActivityPortRole;
use Bitrix\Bizproc\Activity\Enum\ActivityPortType;
use Bitrix\Bizproc\Activity\Enum\ActivityType;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunNodeModesFlag;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunSideEffectsFlag;
use Bitrix\Main\Config\Feature;

/**
 * The test run modes a node offers, told by the way the node is built rather than by its SIDE_EFFECT.
 */
final class NodeModePolicy
{
	public const MODE_EXECUTE = 'execute';
	public const MODE_SKIP = 'skip';
	public const MODE_TEST = 'test';
	public const MODE_PIN = NodeDecisionBuilder::MODE_PIN;

	public const ROW_NONE = 'none';
	public const ROW_CONTAINER = 'container';
	public const ROW_ROW = 'row';

	private const SWITCH_TYPE = 'switchnode';
	private const BRANCHING_ROLES = [
		ActivityPortRole::Positive->value,
		ActivityPortRole::Negative->value,
		ActivityPortRole::LoopBody->value,
		ActivityPortRole::LoopExit->value,
	];
	private const LOOP_ROLES = [ActivityPortRole::LoopBody->value, ActivityPortRole::LoopExit->value];

	public function __construct(private readonly SafetyPolicy $safetyPolicy = new SafetyPolicy())
	{
	}

	public static function isEnabled(): bool
	{
		return Feature::isEnabled(TestRunSideEffectsFlag::class) && Feature::isEnabled(TestRunNodeModesFlag::class);
	}

	/** @return self::ROW_* */
	public function rowKindOf(array $node, ?array $description): string
	{
		$nodeType = $description['NODE_TYPE'] ?? null;
		if (
			$nodeType === ActivityNodeType::TRIGGER->value
			|| in_array(ActivityType::TRIGGER->value, (array)($description['TYPE'] ?? []), true)
		)
		{
			return self::ROW_NONE;
		}

		if ($nodeType === ActivityNodeType::COMPLEX->value)
		{
			return mb_strtolower((string)($node['Type'] ?? '')) === self::SWITCH_TYPE
				? self::ROW_ROW
				: self::ROW_CONTAINER
			;
		}

		$isWithoutLogic = in_array(
			$nodeType,
			[ActivityNodeType::FRAME->value, ActivityNodeType::COMMENT->value],
			true,
		);

		return $isWithoutLogic || !$this->isPlacedByDesigner($description) ? self::ROW_CONTAINER : self::ROW_ROW;
	}

	/**
	 * The wrappers the designer builds around actions on its own (a condition or an output of a complex node,
	 * a loop, a sequence) are not placed as nodes or actions, so they have no ref in the editor.
	 */
	private function isPlacedByDesigner(?array $description): bool
	{
		if (!isset($description['TYPE']))
		{
			return true;
		}

		$types = (array)$description['TYPE'];

		return in_array(ActivityType::NODE->value, $types, true)
			|| in_array(ActivityType::NODE_ACTION->value, $types, true)
		;
	}

	/**
	 * @param list<array{id: string, title: string}>|null $ports {@see NodeDecisionBuilder::portsOf()}
	 * @param bool $hasOutputs the node returns data, {@see NodeDecisionBuilder::outputsOf()}: a node that may be
	 * skipped and returns nothing has nothing to pin
	 * @param bool $canRunTask a task of the test run is safe to create, {@see SafetyPolicy::canRunTask()}
	 * @return array{
	 *     modes: list<string>,
	 *     unavailable: array<string, string>,
	 *     pinPorts: list<array{id: string, title: string}>|null,
	 * } the modes with execute first, the codes of the reasons by the modes left out
	 */
	public function modesOf(
		array $node,
		?array $description,
		?array $ports,
		bool $hasFields,
		bool $hasOutputs,
		bool $pinEnabled,
		bool $canRunTask,
	): array
	{
		$type = (string)($node['Type'] ?? '');
		$isSwitch = mb_strtolower($type) === self::SWITCH_TYPE;
		$isTask = !$this->safetyPolicy->canSkip($type);
		$taskReason = $isTask && !$canRunTask ? 'task_unsafe' : null;
		$roles = $this->outputRolesOf($description);
		$isBranching = $isSwitch
			|| max(count($roles), count($ports ?? [])) >= 2
			|| array_intersect(self::BRANCHING_ROLES, $roles) !== []
		;

		$skipReason = $isTask ? 'task' : ($isBranching ? 'branching' : null);
		[$pinPorts, $pinReason] = $this->pinOf($ports, $roles, $isSwitch, $pinEnabled, $taskReason);
		if ($pinReason === null && !$hasOutputs && $skipReason === null)
		{
			[$pinPorts, $pinReason] = [null, 'pin_no_outputs'];
		}
		$unavailable = array_filter([
			self::MODE_SKIP => $skipReason,
			self::MODE_TEST => $taskReason
				?? ($isBranching && !$isTask ? 'router' : ($hasFields ? null : 'no_fields'))
			,
			self::MODE_PIN => $pinReason,
		]);
		$available = array_diff([self::MODE_SKIP, self::MODE_TEST, self::MODE_PIN], array_keys($unavailable));

		return [
			'modes' => [self::MODE_EXECUTE, ...$available],
			'unavailable' => $unavailable,
			'pinPorts' => $pinPorts,
		];
	}

	/**
	 * @param array<string, string> $roles
	 * @return array{0: list<array{id: string, title: string}>|null, 1: ?string}
	 */
	private function pinOf(?array $ports, array $roles, bool $isSwitch, bool $pinEnabled, ?string $taskReason): array
	{
		if (!$pinEnabled)
		{
			return [null, 'pin_disabled'];
		}
		if ($taskReason !== null)
		{
			return [null, $taskReason];
		}
		if ($isSwitch)
		{
			return [null, 'pin_switch'];
		}

		$isLoop = array_intersect(self::LOOP_ROLES, $roles) !== [];
		if ($isLoop && $ports !== null)
		{
			$ports = array_values(array_filter(
				$ports,
				static fn(array $port): bool => ($roles[$port['id']] ?? null) === ActivityPortRole::LoopExit->value,
			));
		}

		return $ports === null || ($isLoop && $ports === []) ? [null, 'pin_no_ports'] : [$ports, null];
	}

	/** @return array<string, string> the roles of the declared output ports by their ids, '' for no role */
	private function outputRolesOf(?array $description): array
	{
		$roles = [];
		foreach ((array)($description['NODE_SETTINGS']['ports'] ?? []) as $port)
		{
			if (is_array($port) && ($port['type'] ?? null) === ActivityPortType::Output->value)
			{
				$roles[(string)($port['id'] ?? '')] = (string)($port['role'] ?? '');
			}
		}

		return $roles;
	}
}
