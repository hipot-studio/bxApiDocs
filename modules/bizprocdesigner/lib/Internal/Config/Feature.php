<?php

namespace Bitrix\BizprocDesigner\Internal\Config;

use Bitrix\Bizproc\Public\Feature\Node\ProcessControlNodesFlag;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Internal\Service\ProcessData\ProcessDataFeature;
use Bitrix\Bizproc\Public\Feature\DataView\DataViewFlag;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunNodeModesFlag;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunSideEffectsFlag;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\RunDiagnosticsProvider;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityService;
use Bitrix\Bizproc\Public\Service\LastValues\LastValuesService;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\PilotEditorStateService;
use Bitrix\BizprocDesigner\Public\Feature\Editor\DebugBarFlag;
use Bitrix\BizprocDesigner\Public\Feature\Editor\FieldsFrameworkFlag;
use Bitrix\BizprocDesigner\Public\Feature\Editor\RulesSummaryFlag;
use Bitrix\BizprocDesigner\Public\Feature\Node\NodeLoopFlag;
use Bitrix\BizprocDesigner\Public\Features\ComponentLibrary;
use Bitrix\Main;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\BizprocDesigner\Internal\Trait\SingletonTrait;
use Bitrix\Main\ObjectNotFoundException;

class Feature
{
	use SingletonTrait;

	private const MODULE_NAME = 'bizprocdesigner';

	/**
	 * Activity classes kept out of every catalog of the editor until their flag is on. Templates that
	 * already carry such a node still load and run: only offering the node for a new placement is closed.
	 */
	private const ACTIVITY_CLASS_FLAGS = [
		'ProcessCompletedTrigger' => ProcessControlNodesFlag::class,
		'ProcessErrorTrigger' => ProcessControlNodesFlag::class,
		'ProcessStoppedTrigger' => ProcessControlNodesFlag::class,
		'ProcessPublishedTrigger' => ProcessControlNodesFlag::class,
		'ProcessStartedTrigger' => ProcessControlNodesFlag::class,
		'ProcessStallTrigger' => ProcessControlNodesFlag::class,
		'ProcessRunTooLongTrigger' => ProcessControlNodesFlag::class,
		'ProcessTaskUnansweredTrigger' => ProcessControlNodesFlag::class,
	];

	public function isDebugBarAvailable(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(DebugBarFlag::class);
	}

	/**
	 * The test run of a template from a trigger node has no flag of its own: it lives inside the debugger
	 * of the editor and is watched by the journal of the debugger of bizproc, so it follows both switches.
	 */
	public function isTestRunAvailable(): bool
	{
		return $this->isDebugBarAvailable() && Main\Config\Feature::isEnabled(ProcessDebuggerFlag::class);
	}

	public function isTestRunSideEffectsAvailable(): bool
	{
		return $this->isTestRunAvailable() && Main\Config\Feature::isEnabled(TestRunSideEffectsFlag::class);
	}

	public function isTestRunNodeModesAvailable(): bool
	{
		return $this->isTestRunSideEffectsAvailable() && Main\Config\Feature::isEnabled(TestRunNodeModesFlag::class);
	}

	/**
	 * The states of the nodes of the run of a debug session live in the debug bar and are read from the journal
	 * of the debugger of bizproc, so they follow both switches of the debugger.
	 */
	public function isRunDiagnosticsAvailable(): bool
	{
		return
			$this->isDebugBarAvailable()
			&& Main\Config\Feature::isEnabled(ProcessDebuggerFlag::class)
			&& $this->hasRunDiagnosticsProvider()
		;
	}

	/**
	 * The two modules ship in separate updates: a bizproc of an earlier update has no states of the nodes by
	 * a debug session.
	 */
	protected function hasRunDiagnosticsProvider(): bool
	{
		return Main\Loader::includeModule('bizproc')
			&& method_exists(RunDiagnosticsProvider::class, 'getSessionNodes')
		;
	}

	public function isNodeLoopAvailable(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(NodeLoopFlag::class);
	}

	/**
	 * The note discussions are always available. The method is kept for bizproc up to its current version,
	 * which still asks it before answering the hint of the mentions.
	 *
	 * @deprecated Always true; kept for bizproc up to its current version.
	 */
	public function areTemplateNotesAvailable(): bool
	{
		return true;
	}

	/**
	 * Closes the whole surface of the library of the reusable assemblies: both the entry points of the
	 * client and every action of its controller, so a disabled feature is refused on the server and not
	 * merely hidden in the interface (DTO-04).
	 *
	 * The only flag of this registry kept in the package of the main module rather than in an option of the
	 * editor: the feature is new, and a new flag belongs to the mechanism the repository moved to
	 * ({@see \Bitrix\Main\Config\Feature}, main 26.700.0 and up). What the neighbours above answer by is not
	 * touched - migrating them is the business of their own tasks. The registry of the codes stays the one
	 * place that turns the verdict into the `componentLibrary` code of the client, so nothing but this line
	 * knows where the verdict comes from.
	 */
	public function isComponentLibraryAvailable(): bool
	{
		return Main\Config\Feature::isEnabled(ComponentLibrary::class);
	}

	public function areDataTablesAvailable(): bool
	{
		return Main\Config\Feature::isEnabled(DataViewFlag::class);
	}

	/**
	 * The window of the designer and the server rules of the labels are one feature flag: bizproc is asked,
	 * the state is not repeated here.
	 */
	public function isProcessDataAvailable(): bool
	{
		return ProcessDataFeature::isEnabled();
	}

	public function isActivityClassOffered(?string $activityClass): bool
	{
		$flag = self::ACTIVITY_CLASS_FLAGS[(string)$activityClass] ?? null;

		return $flag === null || Main\Config\Feature::isEnabled($flag);
	}

	/**
	 * Closes only the summary of the node settings shown by the settings panel: the providers and the
	 * content block of the canvas are resolved regardless of the flag.
	 */
	public function isRulesSummaryAvailable(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(RulesSummaryFlag::class);
	}

	public function isFieldsFrameworkAvailable(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(FieldsFrameworkFlag::class);
	}

	/**
	 * Showing the values of the last run makes sense only while bizproc really captures them, so the editor
	 * asks that module: a bizproc of an earlier update may still answer that it does not.
	 */
	public function isLastRunValuesAvailable(): bool
	{
		return Main\Loader::includeModule('bizproc') && $this->isLastRunValuesOfferedByBizproc();
	}

	protected function isLastRunValuesOfferedByBizproc(): bool
	{
		return (new LastValuesService())->isAvailable();
	}

	/**
	 * The choice of the audience may only be offered while the module of the processes really accepts
	 * a pilot publication, so the editor asks that module: a bizproc of an earlier update may still refuse it.
	 */
	public function isPilotPublicationAvailable(): bool
	{
		return Main\Loader::includeModule('bizproc') && $this->isPilotPublicationAcceptedByBizproc();
	}

	protected function isPilotPublicationAcceptedByBizproc(): bool
	{
		return (new PilotEditorStateService())->isFeatureEnabled();
	}

	public function getAgentTokenTtl(): int
	{
		$ttl = (int)Main\Config\Option::get(self::MODULE_NAME, 'agent_token_ttl', 86400);

		// A non-positive TTL would make the token expire at or before creation (expire_at <= now),
		// breaking the whole lifecycle; fall back to the safe default for such invalid overrides.
		if ($ttl <= 0)
		{
			return 86400;
		}

		return $ttl;
	}

	public function isTemplateBlocksAvailable(): bool
	{
		return ServiceLocator::getInstance()->get('bizprocdesigner.template.blocks.availability')->isEnabled();
	}

	/**
	 * @return list<string>
	 */
	public function getAvailableFeatureCodes(): array
	{
		$featureCodes = [];
		if ($this->isTemplateBlocksAvailable())
		{
			$featureCodes[] = 'templateBlocks';
		}

		if ($this->isDebugBarAvailable())
		{
			$featureCodes[] = 'debugBar';
		}

		if ($this->isTestRunAvailable())
		{
			$featureCodes[] = 'testRun';
		}

		if ($this->isTestRunSideEffectsAvailable())
		{
			$featureCodes[] = 'testRunSideEffects';
		}

		if ($this->isTestRunNodeModesAvailable())
		{
			$featureCodes[] = 'testRunNodeModes';
		}

		if ($this->areDataTablesAvailable())
		{
			$featureCodes[] = 'dataTables';
		}

		if ($this->isLastRunValuesAvailable())
		{
			$featureCodes[] = 'lastRunValues';
		}

		if ($this->isPilotPublicationAvailable())
		{
			$featureCodes[] = 'pilotPublication';
		}

		if ($this->isRulesSummaryAvailable())
		{
			$featureCodes[] = 'rulesSummary';
		}

		if ($this->isProcessDataAvailable())
		{
			$featureCodes[] = 'processData';
		}

		if ($this->isComponentLibraryAvailable())
		{
			$featureCodes[] = 'componentLibrary';
		}

		if ($this->isFieldsFrameworkAvailable())
		{
			$featureCodes[] = 'fieldsFramework';
		}

		if ($this->isRunDiagnosticsAvailable())
		{
			$featureCodes[] = 'runDiagnostics';
		}

		return $featureCodes;
	}

	/**
	 * @return list<string>
	 */
	public function getLockedFeatureCodes(): array
	{
		$lockedCodes = [];

		if (!$this->isExternalAiAgentUnlocked())
		{
			$lockedCodes[] = 'externalAiAgent';
		}

		return $lockedCodes;
	}

	/**
	 * The single server-side gate of the external AI agent feature: the feature is unlocked for the portal
	 * (AI tariff + region). The REST availability filter and the agent-token issuance controller call it so
	 * a locked feature is refused on the server, not merely hidden in the UI.
	 *
	 * @throws CircularDependencyException
	 * @throws ObjectNotFoundException
	 */
	public function isExternalAiAgentAccessible(): bool
	{
		return $this->isExternalAiAgentUnlocked();
	}

	/**
	 * @throws CircularDependencyException
	 * @throws ObjectNotFoundException
	 */
	private function isExternalAiAgentUnlocked(): bool
	{
		try
		{
			$aiAgentsFeature = ServiceLocator::getInstance()->get(AiAgentsFeature::class);
		}
		catch (ServiceNotFoundException)
		{
			$aiAgentsFeature = null;
		}

		if ($aiAgentsFeature !== null && !$aiAgentsFeature->isAvailable())
		{
			return false;
		}

		try
		{
			$regionService = ServiceLocator::getInstance()->get(RegionAvailabilityService::class);
		}
		catch (ServiceNotFoundException)
		{
			$regionService = null;
		}

		if ($regionService !== null && !$regionService->isAvailable())
		{
			return false;
		}

		return true;
	}
}
