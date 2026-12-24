<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class SafetyPolicy
{
	public const TASK_EVENTS = [
		'OnTaskAdd', 'OnTaskUpdate', 'OnTaskDelete', 'OnTaskMarkCompleted', 'OnTaskNodeReminder',
	];
	private const VERIFIED_TEST_ACTIVITIES = ['tasknode', 'mailactivity', 'createcrmdealdocumentactivity'];
	private const UNSKIPPABLE_ACTIVITIES = ['tasknode'];
	private const SETTINGS_KEYS = ['mode', 'targets'];

	public function isValidDeclaration(array $declaration): bool
	{
		if (!in_array($declaration['defaultMode'] ?? null, ['skip', 'test'], true))
		{
			return false;
		}

		if (!is_array($declaration['targets'] ?? null) || !is_array($declaration['safeValues'] ?? null))
		{
			return false;
		}

		foreach ($declaration['targets'] as $target)
		{
			if (
				!is_array($target)
				|| !is_string($target['id'] ?? null)
				|| $target['id'] === ''
				|| !$this->isValidPath($target['path'] ?? null)
				|| !is_string($target['field'] ?? null)
				|| !array_key_exists('emptyValue', $target)
				|| (array_key_exists('source', $target) && $target['source'] !== 'owner')
				|| (array_key_exists('valueType', $target) && !$this->isUserListTarget($target))
			)
			{
				return false;
			}
		}

		$targetIds = array_column($declaration['targets'], 'id');
		foreach ($declaration['targets'] as $target)
		{
			if (array_key_exists('sameAs', $target) && !$this->isValidReference($target['sameAs'], $targetIds))
			{
				return false;
			}
		}

		foreach ($declaration['safeValues'] as $safeValue)
		{
			if (
				!is_array($safeValue)
				|| !$this->isValidPath($safeValue['path'] ?? null)
				|| !array_key_exists('value', $safeValue)
			)
			{
				return false;
			}
		}

		return true;
	}

	public function canBuildSubstitution(array $declaration): bool
	{
		return $declaration['targets'] !== [] || $declaration['safeValues'] !== [];
	}

	public function isVerifiedTestActivity(string $type): bool
	{
		return in_array(mb_strtolower($type), self::VERIFIED_TEST_ACTIVITIES, true);
	}

	public function canSkip(string $type): bool
	{
		return !in_array(mb_strtolower($type), self::UNSKIPPABLE_ACTIVITIES, true);
	}

	public function settingsSchemaOf(string $type, mixed $sideEffect): string
	{
		return hash('sha256', Json::encode([$type, $sideEffect]));
	}

	/** @return list<string> the default mode first */
	public function allowedModesOf(string $type, array $declaration): array
	{
		return $this->canBuildSubstitution($declaration) ? $this->modesOf($type, $declaration) : ['skip'];
	}

	public function isValidSettings(string $type, array $declaration, array $settings): bool
	{
		$targets = array_column(
			array_filter($declaration['targets'], static fn(array $target): bool => !isset($target['sameAs'])),
			null,
			'id',
		);

		return $this->isValidSettingsOf($settings, $this->modesOf($type, $declaration), $targets);
	}

	/**
	 * @param list<string> $allowedModes
	 * @param array<string, array{source?: ?string, emptyValue: mixed, valueType?: ?string}> $targets by id
	 */
	public function isValidSettingsOf(array $settings, array $allowedModes, array $targets): bool
	{
		$mode = $settings['mode'] ?? null;
		$values = $settings['targets'] ?? [];
		if (
			array_diff(array_keys($settings), self::SETTINGS_KEYS) !== []
			|| !in_array($mode, $allowedModes, true)
			|| !is_array($values)
		)
		{
			return false;
		}

		foreach ($values as $id => $value)
		{
			if (!isset($targets[$id]) || !$this->isSafeTargetValue($value, $targets[$id]))
			{
				return false;
			}
		}

		return true;
	}

	public function isSafeSubstitution(
		string $type,
		array $declaration,
		array $overlay,
		array $taskCallbacks,
		array $documentType,
	): bool
	{
		if (mb_strtolower($type) === 'tasknode')
		{
			return $this->canRunTask($taskCallbacks, $documentType) && $this->isSafeTaskOverlay($overlay);
		}

		return $this->isVerifiedTestActivity($type)
			&& array_filter(
				$declaration['targets'],
				fn(array $target): bool => !$this->isSafeTargetValue($this->valueAt($overlay, $target['path']), $target),
			) === []
		;
	}

	public function valueAt(array $properties, array $path): mixed
	{
		$value = $properties;
		foreach ($path as $segment)
		{
			$value = is_string($value) ? json_decode($value, true) : $value;
			if (!is_array($value) || !array_key_exists($segment, $value))
			{
				return null;
			}
			$value = $value[$segment];
		}

		return $value;
	}

	public function isSafeTaskOverlay(array $overlay): bool
	{
		// the chain of a task node is a value of its executors now; an overlay of a former template may still
		// carry the source of the steps, and then it is held to the very same list of employees
		$isSafeChainSource = !array_key_exists('ChainSource', $overlay) || $this->isUserList($overlay['ChainSource']);
		if (!$this->isUserList($overlay['Users'] ?? null) || !$isSafeChainSource)
		{
			return false;
		}
		$overdue = $overlay['OverdueAction'] ?? null;
		if ($overdue !== [])
		{
			if (!is_array($overdue) || !in_array($overdue['Type'] ?? null, ['reassign', 'autoReject'], true))
			{
				return false;
			}
			if ($overdue['Type'] === 'reassign' && ($overdue['Users'] ?? null) !== $overlay['Users'])
			{
				return false;
			}
		}

		return array_key_exists('OverdueAction', $overlay)
			&& ($overlay['DelegationType'] ?? null) === \CBPTaskDelegationType::None;
	}

	/**
	 * The test values of a task chosen by the author, held to the guarantees of {@see self::isSafeTaskOverlay()}:
	 * the task goes to the executors of the overrides, or else to the owner of the run, and nowhere further.
	 *
	 * @throws ArgumentException the overrides name executors other than employees, {@see self::refusedTaskOverlayOf()}
	 */
	public function secureTaskOverlay(array $overlay, int $ownerId): array
	{
		if ($this->refusedTaskOverlayOf($overlay) !== [])
		{
			throw new ArgumentException('Unsafe test executors of a task');
		}

		$users = \CBPHelper::isEmptyValue($overlay['Users'] ?? null) ? ['user_' . $ownerId] : $overlay['Users'];

		return array_replace($overlay, [
			'Users' => $users,
			'ChainSource' => $users,
			'DelegationType' => \CBPTaskDelegationType::None,
			'OverdueAction' => [],
		]);
	}

	/**
	 * The overrides of a task leave the executors empty, the task then goes to the owner of the run, or name
	 * the employees themselves, as {@see self::isSafeTaskOverlay()} requires: a group is refused, not replaced.
	 *
	 * @return list<string> the properties of the overlay a task of the test is refused
	 */
	public function refusedTaskOverlayOf(array $overlay): array
	{
		$users = $overlay['Users'] ?? null;

		return \CBPHelper::isEmptyValue($users) || $this->isUserList($users) ? [] : ['Users'];
	}

	/** @return array<string, array> the handlers of {@see self::TASK_EVENTS} by the events */
	public static function taskCallbacks(): array
	{
		$callbacks = [];
		foreach (self::TASK_EVENTS as $event)
		{
			$callbacks[$event] = GetModuleEvents('bizproc', $event, true);
		}

		return $callbacks;
	}

	public function canRunTask(array $callbacks, array $documentType): bool
	{
		if ($documentType !== \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType())
		{
			return false;
		}
		foreach (self::TASK_EVENTS as $event)
		{
			if (!is_array($callbacks[$event] ?? null))
			{
				return false;
			}
			foreach ($callbacks[$event] as $callback)
			{
				if (!$this->isAllowedTaskHandler($event, $callback))
				{
					return false;
				}
			}
		}

		return true;
	}

	public function isAllowedTaskHandler(string $event, mixed $callback): bool
	{
		return is_array($callback)
			&& $event === 'OnTaskAdd'
			&& ($callback['TO_MODULE_ID'] ?? null) === 'bizproc'
			&& ($callback['TO_CLASS'] ?? null) === \Bitrix\Bizproc\Internal\Service\Approval\TaskListener::class
			&& ($callback['TO_METHOD'] ?? null) === 'onTaskAdd'
			&& in_array($callback['TO_PATH'] ?? null, [null, ''], true)
			&& in_array($callback['TO_METHOD_ARG'] ?? null, [null, '', []], true)
			&& !array_key_exists('CALLBACK', $callback)
		;
	}

	/** @return list<string> */
	private function modesOf(string $type, array $declaration): array
	{
		if (!$this->canSkip($type))
		{
			return ['test'];
		}

		return $declaration['defaultMode'] === 'test' ? ['test', 'skip'] : ['skip', 'test'];
	}

	private function isSafeTargetValue(mixed $value, array $target): bool
	{
		return ($target['source'] ?? null) !== 'owner' && $this->isUserListTarget($target)
			? $this->isEmptyOrUserList($value)
			: $this->isLiteralOf($value, $target)
		;
	}

	private function isUserListTarget(array $target): bool
	{
		return ($target['valueType'] ?? null) === 'users' && $target['emptyValue'] === [];
	}

	private function isLiteralOf(mixed $value, array $target): bool
	{
		if (($target['source'] ?? null) === 'owner')
		{
			return $this->isUserList($value);
		}

		if (is_array($target['emptyValue']))
		{
			return is_array($value)
				&& array_is_list($value)
				&& array_filter($value, fn(mixed $item): bool => !$this->isLiteralString($item)) === []
			;
		}

		return get_debug_type($value) === get_debug_type($target['emptyValue'])
			&& (!is_string($value) || $this->isLiteralString($value))
		;
	}

	private function isLiteralString(mixed $value): bool
	{
		return is_string($value)
			&& !\CBPActivity::isExpression($value)
			&& preg_match(\CBPActivity::ValueInlinePattern, $value) !== 1
			&& preg_match(\CBPActivity::CalcInlinePattern, $value) !== 1
		;
	}

	private function isEmptyOrUserList(mixed $users): bool
	{
		return $users === [] || $this->isUserList($users);
	}

	private function isUserList(mixed $users): bool
	{
		if (!is_array($users) || !array_is_list($users) || $users === [])
		{
			return false;
		}
		foreach ($users as $user)
		{
			if (!is_string($user) || preg_match('/^user_[1-9][0-9]*$/D', $user) !== 1)
			{
				return false;
			}
		}

		return true;
	}

	private function isValidReference(mixed $sameAs, array $targetIds): bool
	{
		if (!is_array($sameAs) || $sameAs === [])
		{
			return false;
		}
		foreach ($sameAs as $key => $targetId)
		{
			if (!is_string($key) || !in_array($targetId, $targetIds, true))
			{
				return false;
			}
		}

		return true;
	}

	private function isValidPath(mixed $path): bool
	{
		return is_array($path)
			&& array_is_list($path)
			&& $path !== []
			&& array_filter($path, static fn(mixed $segment): bool => !is_string($segment) || $segment === '') === [];
	}
}
