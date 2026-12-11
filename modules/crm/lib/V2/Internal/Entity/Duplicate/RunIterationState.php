<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

final class RunIterationState
{
	public const VERSION = 1;
	public const STAGE_SEARCH = 'search';
	public const STAGE_PROGRESS_INIT = 'progress_init';
	public const STAGE_RESETTING = 'resetting';
	private const MAX_BUCKET_CURSOR_LENGTH = 133;
	private const MAX_FIELD_ID_LENGTH = 100;

	public string $stage = self::STAGE_SEARCH;
	public int $iteration = 1;
	public ?int $selectionSizeBeforeMerge = null;
	public bool $mergeSucceeded = false;
	public ?int $unresolvedEntities = null;
	public int $priorSkippedBuckets = 0;
	public ?array $pendingDonorIds = null;
	public int $progressInitCursor = 0;
	public int $progressInitPendingEntities = 0;
	public int $groupFinalizeCursor = 0;
	public int $groupFinalizeDelta = 0;
	private ?array $pick = null;
	private ?array $grouping = null;

	private function __construct()
	{
	}

	public static function fromJson(?string $json): self
	{
		$state = new self();
		if ($json === null || $json === '')
		{
			return $state;
		}

		$raw = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		if (!is_array($raw))
		{
			throw new \UnexpectedValueException('Invalid duplicate search iteration state');
		}
		if (($raw['kind'] ?? null) === 'grouping')
		{
			$state->setGrouping($raw);

			return $state;
		}

		if (!array_key_exists('version', $raw))
		{
			$state->setPick($raw);

			return $state;
		}

		if ($raw['version'] !== self::VERSION)
		{
			throw new \UnexpectedValueException('Unsupported duplicate search iteration state version');
		}

		$stage = $raw['stage'] ?? self::STAGE_SEARCH;
		if (!in_array($stage, [self::STAGE_SEARCH, self::STAGE_PROGRESS_INIT, self::STAGE_RESETTING], true))
		{
			throw new \UnexpectedValueException('Invalid duplicate search iteration stage');
		}
		$state->stage = $stage;

		foreach ([
			'iteration', 'selectionSizeBeforeMerge', 'unresolvedEntities', 'priorSkippedBuckets',
			'progressInitCursor', 'progressInitPendingEntities', 'groupFinalizeCursor', 'groupFinalizeDelta',
		] as $field)
		{
			if (!array_key_exists($field, $raw))
			{
				continue;
			}

			$value = $raw[$field];
			if (in_array($field, ['selectionSizeBeforeMerge', 'unresolvedEntities'], true) && $value === null)
			{
				continue;
			}
			if (!is_int($value) || $value < ($field === 'iteration' ? 1 : 0))
			{
				throw new \UnexpectedValueException('Invalid duplicate search iteration counter: ' . $field);
			}
			$state->{$field} = $value;
		}

		if (array_key_exists('mergeSucceeded', $raw))
		{
			if (!is_bool($raw['mergeSucceeded']))
			{
				throw new \UnexpectedValueException('Invalid duplicate search merge confirmation');
			}
			$state->mergeSucceeded = $raw['mergeSucceeded'];
		}
		$pendingDonorIds = $raw['pendingDonorIds'] ?? null;
		if ($pendingDonorIds !== null)
		{
			if (!is_array($pendingDonorIds) || count($pendingDonorIds) > 49)
			{
				throw new \UnexpectedValueException('Invalid pending duplicate merge donors');
			}
			foreach ($pendingDonorIds as $donorId)
			{
				if (!is_int($donorId) || $donorId < 1)
				{
					throw new \UnexpectedValueException('Invalid pending duplicate merge donor ID');
				}
			}
			$state->pendingDonorIds = array_values($pendingDonorIds);
		}

		$pick = $raw['pick'] ?? null;
		if ($pick !== null && !is_array($pick))
		{
			throw new \UnexpectedValueException('Invalid auto-merge survivor selection state');
		}
		$state->setPick($pick);
		$grouping = $raw['grouping'] ?? null;
		if ($grouping !== null && !is_array($grouping))
		{
			throw new \UnexpectedValueException('Invalid duplicate grouping checkpoint');
		}
		$state->setGrouping($grouping);

		return $state;
	}

	public function toJson(): string
	{
		return json_encode([
			'version' => self::VERSION,
			'stage' => $this->stage,
			'iteration' => $this->iteration,
			'selectionSizeBeforeMerge' => $this->selectionSizeBeforeMerge,
			'mergeSucceeded' => $this->mergeSucceeded,
			'unresolvedEntities' => $this->unresolvedEntities,
			'priorSkippedBuckets' => $this->priorSkippedBuckets,
			'pendingDonorIds' => $this->pendingDonorIds,
			'progressInitCursor' => $this->progressInitCursor,
			'progressInitPendingEntities' => $this->progressInitPendingEntities,
			'groupFinalizeCursor' => $this->groupFinalizeCursor,
			'groupFinalizeDelta' => $this->groupFinalizeDelta,
			'pick' => $this->pick,
			'grouping' => $this->grouping,
		], JSON_THROW_ON_ERROR);
	}

	public function getPick(): ?array
	{
		return $this->pick;
	}

	public function getGrouping(): ?array
	{
		return $this->grouping;
	}

	public function setGrouping(?array $grouping): void
	{
		if ($grouping === null)
		{
			$this->grouping = null;

			return;
		}
		$bucket = $grouping['bucket'] ?? '';
		$rawState = $grouping['state'] ?? [];
		if (($grouping['kind'] ?? null) !== 'grouping' || ($grouping['version'] ?? 1) !== 1
			|| !is_string($bucket) || strlen($bucket) > self::MAX_BUCKET_CURSOR_LENGTH || !is_array($rawState))
		{
			throw new \UnexpectedValueException('Invalid duplicate grouping checkpoint');
		}
		$normalized = ['kind' => 'grouping', 'version' => 1, 'bucket' => $bucket];
		foreach (['pair', 'left', 'right'] as $field)
		{
			$value = $grouping[$field] ?? 0;
			if (!is_int($value) || $value < 0)
			{
				throw new \UnexpectedValueException('Invalid duplicate grouping cursor');
			}
			$normalized[$field] = $value;
		}
		$normalized['state'] = [];
		foreach (['group', 'condition', 'leftAfter', 'rightAfter'] as $field)
		{
			$value = $rawState[$field] ?? 0;
			if (!is_int($value) || $value < 0)
			{
				throw new \UnexpectedValueException('Invalid duplicate grouping cursor');
			}
			$normalized['state'][$field] = $value;
		}
		$matched = $rawState['matched'] ?? [];
		if (!is_array($matched) || count($matched) > SearchRule::MAX_CONDITIONS)
		{
			throw new \UnexpectedValueException('Invalid duplicate grouping matches');
		}
		foreach ($matched as $match)
		{
			if (!is_array($match) || count($match) !== 3 || !is_string($match[0] ?? null)
				|| strlen($match[0]) > self::MAX_FIELD_ID_LENGTH || !is_int($match[1] ?? null) || !is_int($match[2] ?? null)
				|| $match[1] <= 0 || $match[2] <= 0)
			{
				throw new \UnexpectedValueException('Invalid duplicate grouping match');
			}
		}
		$normalized['state']['matched'] = array_values($matched);
		$this->grouping = $normalized;
	}

	public function setPick(?array $pick): void
	{
		if ($pick === null)
		{
			$this->pick = null;

			return;
		}

		$normalized = [];
		foreach (['winner', 'runnerUp'] as $name)
		{
			if (!array_key_exists($name, $pick))
			{
				throw new \UnexpectedValueException('Invalid auto-merge survivor selection state');
			}
			$candidate = $pick[$name];
			$normalized[$name] = null;
			if ($candidate === null)
			{
				continue;
			}
			if (!is_array($candidate))
			{
				throw new \UnexpectedValueException('Invalid auto-merge survivor selection candidate');
			}
			foreach (['entityId', 'fullness', 'history', 'freshness', 'age'] as $field)
			{
				if (!isset($candidate[$field]) || !is_int($candidate[$field]))
				{
					throw new \UnexpectedValueException('Invalid auto-merge survivor selection candidate');
				}
				$normalized[$name][$field] = $candidate[$field];
			}
		}
		$this->pick = $normalized;
	}
}
