<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\Pipeline;

use Bitrix\Crm\Copilot\ManualLaunch\Availability;
use Bitrix\Crm\Copilot\ManualLaunch\LaunchSnapshot;
use Bitrix\Crm\Copilot\ManualLaunch\PermissionMap;
use Bitrix\Crm\Copilot\ManualLaunch\SnapshotCodec;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Crm\Integration\AI\Operation\ScoreCallV2;
use Bitrix\Crm\Integration\AI\Operation\SelectCallScoreScript;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final readonly class StepContext
{
	public function __construct(
		private int $activityId,
		private int $userId,
		private string $scenarioName,
		private bool $isManualLaunch,
		private ?string $activityProvider = null,
		/**
		 * Explicit fill target for the manual launch path: the entity from whose timeline the user
		 * clicked the CoPilot button. When set (manual launch only), FillItemFields fills exactly this
		 * entity and the pipeline does NOT re-resolve the target via TargetResolver (ALG-01, single-target).
		 * Null for the auto path, where TargetResolver picks the priority Deal/Lead as before.
		 */
		private ?ItemIdentifier $manualTarget = null,
		/**
		 * Additional context for step creation.
		 * Currently only `assessmentSettingsId` is set in production (from CallQualityAssessment controller).
		 * Other keys (storageTypeId, storageElementId, screeningTarget, targetEntityTypeId, targetEntityId)
		 * are reserved for future AutoLauncher migration to PipelineExecutor.
		 */
		private array $extra = [],
		private ?string $launchSnapshot = null,
		private ?int $launchSnapshotVersion = null,
	)
	{
	}

	public function getActivityId(): int
	{
		return $this->activityId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getScenarioName(): string
	{
		return $this->scenarioName;
	}

	public function isManualLaunch(): bool
	{
		return $this->isManualLaunch;
	}

	public function getActivityProvider(): ?string
	{
		return $this->activityProvider;
	}

	/**
	 * The entity clicked in the timeline for a manual launch, or null for the auto path.
	 * @see self::$manualTarget
	 */
	public function getManualTarget(): ?ItemIdentifier
	{
		return $this->manualTarget;
	}

	/**
	 * Single source of truth for the FillItemFields target (ALG-01, single-target).
	 * Manual launch: the clicked entity carried in the context — no re-resolve.
	 * Auto path (or manual without an explicit clicked target — defensive): the priority
	 * Deal/Lead resolved via TargetResolver, unchanged.
	 *
	 * Shared by StepFactory (operation creation) and StepResultResolver (reuse/short-circuit lookup)
	 * so both key on exactly the same target.
	 */
	public function resolveFillTarget(TargetResolver $targetResolver): ?ItemIdentifier
	{
		if (($this->hasLaunchSnapshot() || $this->isManualLaunch) && $this->manualTarget !== null)
		{
			return $this->manualTarget;
		}

		return $targetResolver->findTarget($this->activityId);
	}

	public function getExtra(string $key, mixed $default = null): mixed
	{
		return $this->extra[$key] ?? $default;
	}

	public function hasLaunchSnapshot(): bool
	{
		return $this->launchSnapshot !== null || $this->launchSnapshotVersion !== null
			|| array_key_exists('crmAiLaunch', $this->extra)
			|| array_key_exists('crmAiLaunchVersion', $this->extra)
		;
	}

	public function getLaunchSnapshot(): mixed
	{
		return $this->launchSnapshot ?? ($this->extra['crmAiLaunch'] ?? null);
	}

	public function getLaunchSnapshotVersion(): mixed
	{
		return $this->launchSnapshotVersion ?? ($this->extra['crmAiLaunchVersion'] ?? null);
	}

	public function withLaunchSnapshot(string $snapshot, int $version = LaunchSnapshot::VERSION): self
	{
		return new self(
			$this->activityId, $this->userId, $this->scenarioName, $this->isManualLaunch,
			$this->activityProvider, $this->manualTarget, $this->extra, $snapshot, $version,
		);
	}

	public function validateLaunchSnapshot(string $operationClass, bool $beforeFirstDispatch = false): Result
	{
		if (
			$this->getLaunchSnapshotVersion() !== LaunchSnapshot::VERSION
			|| !is_string($this->getLaunchSnapshot())
		)
		{
			return Availability::result($this->scenarioName, [Availability::UNSUPPORTED]);
		}

		return (new SnapshotCodec())->validateForStep(
			$this->getLaunchSnapshot(), $this, $operationClass, $beforeFirstDispatch,
		);
	}

	public function getAdmittedSettings(string $operationClass): ?array
	{
		if (!$this->hasLaunchSnapshot())
		{
			return null;
		}
		$result = $this->validateLaunchSnapshot($operationClass);
		if (!$result->isSuccess())
		{
			return null;
		}
		$data = $result->getData()['snapshot']->toArray();
		$permission = PermissionMap::forOperation($operationClass);
		if (!($data['settings']['scenarioEnabled'] && ($data['settings']['permissions'][$permission] ?? false)))
		{
			return null;
		}

		return $data['settings'];
	}

	public function getWorkflowState(): string
	{
		$state = [
			'completedResults' => $this->getExtra('crmAiCompletedResults', []),
			'continuationOwner' => $this->getExtra('crmAiWorkflowOwner'),
			'selectedResult' => $this->getExtra('crmAiSelectedResult'),
			'triggerDirection' => $this->getExtra('triggerDirection'),
		];
		if ($this->getExtra('analyticsSource') === Dictionary::ELEMENT_DROP_MENU)
		{
			$state['analyticsSource'] = Dictionary::ELEMENT_DROP_MENU;
		}

		return Json::encode($state);
	}

	public static function getLegacyWorkflowState(?string $analyticsSource): string
	{
		return $analyticsSource === Dictionary::ELEMENT_DROP_MENU
			? Json::encode(['analyticsSource' => $analyticsSource])
			: ''
		;
	}

	public static function isLegacyAnalyticsState(mixed $state): bool
	{
		return $state === self::getLegacyWorkflowState(Dictionary::ELEMENT_DROP_MENU);
	}

	public static function fromWorkflowState(string $envelope, int $version, string $state): Result
	{
		if (strlen($state) > 32768)
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		$restored = (new SnapshotCodec())->restore($envelope);
		if (!$restored->isSuccess())
		{
			return $restored;
		}
		try
		{
			$state = Json::decode($state);
		}
		catch (\Bitrix\Main\ArgumentException)
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		$data = $restored->getData()['snapshot']->toArray();
		if ($version !== LaunchSnapshot::VERSION || !is_array($state)
			|| !in_array(array_keys($state), [
				['completedResults', 'continuationOwner', 'selectedResult', 'triggerDirection'],
				['completedResults', 'continuationOwner', 'selectedResult', 'triggerDirection', 'analyticsSource'],
			], true)
			|| (array_key_exists('analyticsSource', $state)
				&& $state['analyticsSource'] !== Dictionary::ELEMENT_DROP_MENU)
			|| !is_array($state['completedResults'])
			|| ($state['triggerDirection'] !== null && !is_int($state['triggerDirection']))
			|| ($state['continuationOwner'] !== null
				&& (!is_string($state['continuationOwner']) || $state['continuationOwner'] === ''
					|| strlen($state['continuationOwner']) > 256)))
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		foreach ($state['completedResults'] as $typeId => $completed)
		{
			if (!in_array($typeId, $data['approvedSteps'], true) || !is_array($completed)
				|| array_keys($completed) !== ['jobId', 'fingerprint']
				|| !is_int($completed['jobId']) || $completed['jobId'] <= 0
				|| !is_string($completed['fingerprint'])
				|| preg_match('/^[a-f0-9]{64}$/D', $completed['fingerprint']) !== 1)
			{
				return Availability::result('', [Availability::UNSUPPORTED]);
			}
		}
		$selection = $state['selectedResult'];
		if ($selection !== null && (!is_array($selection)
			|| array_keys($selection) !== ['jobId', 'hash', 'fingerprint', 'runId']
			|| !is_int($selection['jobId']) || $selection['jobId'] <= 0
			|| !is_string($selection['hash']) || $selection['hash'] === ''
			|| !is_string($selection['fingerprint'])
			|| preg_match('/^[a-f0-9]{64}$/D', $selection['fingerprint']) !== 1
			|| $selection['runId'] !== $data['runId']))
		{
			return Availability::result('', [Availability::UNSUPPORTED]);
		}
		$context = new self(
			$data['anchorId'], $data['initiatorId'], $data['effectiveScenario'], false, $data['provider'],
			$data['target'] === null ? null : new ItemIdentifier(...$data['target']),
			[
				'originalActivityId' => $data['activityId'],
				'sourceOwnerTypeId' => $data['sourceOwner'][0], 'sourceOwnerId' => $data['sourceOwner'][1],
				'targetOwnerTypeId' => $data['targetOwner'][0], 'targetOwnerId' => $data['targetOwner'][1],
				'assessmentSettingsId' => $data['scriptId'],
				'fillFieldsEntityAllowed' => $data['settings']['fillFieldsEntityAllowed'],
				'manualCallAssessment' => true,
				'crmAiCompletedResults' => $state['completedResults'],
				'crmAiWorkflowOwner' => $state['continuationOwner'],
				'crmAiSelectedResult' => $selection,
				'triggerDirection' => $state['triggerDirection'],
				...(isset($state['analyticsSource']) ? ['analyticsSource' => $state['analyticsSource']] : []),
			],
			$envelope, $version,
		);

		return (new Result())->setData(['context' => $context]);
	}

	public function getEffectiveAssessmentSettingsId(): ?int
	{
		$validation = $this->validateLaunchSnapshot(ScoreCallV2::class);
		if (!$validation->isSuccess())
		{
			return null;
		}
		$data = $validation->getData()['snapshot']->toArray();
		if ($data['scriptSelectionMode'] === 'explicit')
		{
			return $data['scriptId'];
		}
		$proof = $this->getExtra('crmAiSelectedResult');
		$completed = $this->getExtra('crmAiCompletedResults', []);
		$completed = is_array($completed) ? ($completed[SelectCallScoreScript::TYPE_ID] ?? null) : null;
		if (!is_array($proof) || !is_array($completed) || ($proof['runId'] ?? null) !== $data['runId']
			|| ($proof['jobId'] ?? null) !== ($completed['jobId'] ?? null)
			|| ($proof['fingerprint'] ?? null) !== ($completed['fingerprint'] ?? null)
			|| !is_int($proof['jobId'] ?? null) || $proof['jobId'] <= 0
			|| !is_string($proof['hash'] ?? null)
			|| JobRepository::getInstance()->getLaunchJobHash($proof['jobId']) !== $proof['hash'])
		{
			return null;
		}
		$selection = JobRepository::getInstance()->getLaunchStepResult(SelectCallScoreScript::class, $this);
		if ($selection === null || $selection->getUserId() !== $data['initiatorId']
			|| $selection->getTarget()?->getEntityTypeId() !== \CCrmOwnerType::Activity
			|| $selection->getTarget()?->getEntityId() !== $data['anchorId'])
		{
			return null;
		}
		$scriptId = $selection->getPayload()?->scriptId;

		return is_int($scriptId) && $scriptId > 0 ? $scriptId : null;
	}

	public function withScenarioName(string $name): self
	{
		return new self(
			$this->activityId,
			$this->userId,
			$name,
			$this->isManualLaunch,
			$this->activityProvider,
			$this->manualTarget,
			$this->extra,
			$this->launchSnapshot,
			$this->launchSnapshotVersion,
		);
	}

	public function withActivityProvider(?string $provider): self
	{
		return new self(
			$this->activityId,
			$this->userId,
			$this->scenarioName,
			$this->isManualLaunch,
			$provider,
			$this->manualTarget,
			$this->extra,
			$this->launchSnapshot,
			$this->launchSnapshotVersion,
		);
	}

	public function withManualTarget(?ItemIdentifier $target): self
	{
		return new self(
			$this->activityId,
			$this->userId,
			$this->scenarioName,
			$this->isManualLaunch,
			$this->activityProvider,
			$target,
			$this->extra,
			$this->launchSnapshot,
			$this->launchSnapshotVersion,
		);
	}

	public function withExtra(string $key, mixed $value): self
	{
		$extra = $this->extra;
		$extra[$key] = $value;

		return new self(
			$this->activityId,
			$this->userId,
			$this->scenarioName,
			$this->isManualLaunch,
			$this->activityProvider,
			$this->manualTarget,
			$extra,
			$this->launchSnapshot,
			$this->launchSnapshotVersion,
		);
	}
}
