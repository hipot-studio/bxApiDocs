<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\SiteButton\Manager;
use Bitrix\Crm\UI\Webpack\CallTracker;
use Bitrix\Crm\UI\Webpack\Guest;
use Bitrix\Main\UI\Extension;
use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The scripts of the sites rebuilt after a committed write of the tracking points, as the screens of legacy
 * rebuild them: a site or an exclusion of a site of Bitrix24 changes the call tracker; the attribution window
 * changes the guest script, the call tracker and, through their agent, the scripts of the site buttons; the deal
 * field of the orders changes the guest script and the build of the call tracker. When both settings change, a
 * step they share runs once, and the rebuild of the call tracker covers its build. The distribution of the
 * numbers and emails is rebuilt by SourceWriteCommit, not here.
 *
 * The write is committed when the scripts are rebuilt, so a failed step is logged and the write still succeeds,
 * as in the UI. A failed script is then left to the agent of legacy that rebuilds it until it succeeds; the
 * scripts of the site buttons are rebuilt by an agent already, a failure to add it is only logged.
 *
 * The guest script and the call tracker, which embeds it, are built with the attribution window of the
 * configuration of the extension crm.tracking.guest, and Extension keeps it from the first read till the end of
 * the process. A process that read it before the write - a batch of REST V3 with two changes of the window, or a
 * site written after a change of the window - builds them with the old window, and the build succeeds. Such a
 * step is logged and left to its agent as well, which builds in a new process.
 *
 * @internal
 */
final class TrackingScriptRebuild
{
	/**
	 * The call tracker of the sites and its editor: CallTracker::rebuildEnabled(). The tracker embeds the guest
	 * script with the attribution window of the configuration the process read.
	 */
	public const STEP_TRACKER = 'tracker';
	/**
	 * The call tracker of the sites alone, built by a fresh instance: CallTracker::rebuild(1). The instance of the
	 * process reads the sites once, so a second build in a batch would miss the sites written in between; the
	 * window of the guest script it embeds is still that of the configuration the process read.
	 */
	public const STEP_TRACKER_BUILD = 'trackerBuild';
	/**
	 * The guest script of the sites: Guest::instance()->build(), with the attribution window of the configuration
	 * the process read.
	 */
	public const STEP_GUEST = 'guest';
	/** The agent that rebuilds the cached scripts of the site buttons. */
	public const STEP_BUTTON_SCRIPTS = 'buttonScripts';

	public const AGENT_TRACKER = '\\' . CallTracker::class . '::rebuildAgent();';
	public const AGENT_GUEST = '\\' . Guest::class . '::rebuildAgent();';

	private const AGENT_BUTTON_SCRIPTS = '\\' . Manager::class . '::updateScriptCacheAgent();';
	private const AGENTS_OF_STEPS = [
		self::STEP_TRACKER => self::AGENT_TRACKER,
		self::STEP_TRACKER_BUILD => self::AGENT_TRACKER,
		self::STEP_GUEST => self::AGENT_GUEST,
	];
	private const LOGGER_ID = 'Default';
	private const MODULE_ID = 'crm';
	private const AGENT_INTERVAL = 60;
	private const REBUILD_AGENT_DELAY = 60;
	private const GUEST_EXTENSION = 'crm.tracking.guest';

	/**
	 * @param Closure(string): mixed|null $build runs a step, one of the STEP_* constants; false or a throw is a
	 * failure; null - the rebuild of legacy the step names
	 * @param Closure(string): mixed|null $defer leaves the rebuild of a failed script to an agent, one of the AGENT_*
	 * constants; false or a throw is a failure; null - the agent is added unless it is waiting already
	 * @param LoggerInterface|null $logger null - the default logger of CRM
	 * @param Closure(): bool|null $isGuestConfigCurrent after a script is built: whether the configuration of the
	 * guest script the process read carries the written attribution window; false or a throw - the step is left to
	 * its agent. null - the configuration of the process is compared with the written window when the rebuilds of
	 * legacy run, and nothing is checked when $build is substituted
	 */
	public function __construct(
		private readonly ?Closure $build = null,
		private readonly ?Closure $defer = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?Closure $isGuestConfigCurrent = null,
	)
	{
	}

	/** After a site or an exclusion of a site of Bitrix24 is written. */
	public function afterSiteChange(): void
	{
		$this->runSteps([self::STEP_TRACKER]);
	}

	/** After the settings are written; nothing is rebuilt when neither of the two changed. */
	public function afterSettingsChange(bool $isWindowChanged, bool $isOrderFieldChanged): void
	{
		if ($isWindowChanged)
		{
			$this->runSteps([self::STEP_GUEST, self::STEP_TRACKER, self::STEP_BUTTON_SCRIPTS]);
		}
		elseif ($isOrderFieldChanged)
		{
			$this->runSteps([self::STEP_GUEST, self::STEP_TRACKER_BUILD]);
		}
	}

	/** @param list<string> $steps */
	private function runSteps(array $steps): void
	{
		foreach ($steps as $step)
		{
			$this->runStep($step);
		}
	}

	private function runStep(string $step): void
	{
		try
		{
			$isBuilt = $this->build !== null ? ($this->build)($step) : self::buildOfLegacy($step);
		}
		catch (Throwable $exception)
		{
			$this->getLogger()->error(
				'The step {step} of the tracking scripts was not run after a write of the tracking points: {message}',
				['step' => $step, 'message' => $exception->getMessage(), 'exception' => $exception],
			);
			$this->deferStep($step);

			return;
		}

		if ($isBuilt === false)
		{
			$this->getLogger()->error(
				'The step {step} of the tracking scripts was not run after a write of the tracking points.',
				['step' => $step],
			);
			$this->deferStep($step);

			return;
		}

		$this->deferIfBuiltWithStaleWindow($step);
	}

	private function deferIfBuiltWithStaleWindow(string $step): void
	{
		// The scripts of the site buttons are built by their agent, in another process.
		$isScriptBuilt = isset(self::AGENTS_OF_STEPS[$step]);
		$isChecked = $this->isGuestConfigCurrent !== null || $this->build === null;
		if (!$isScriptBuilt || !$isChecked)
		{
			return;
		}

		$context = ['step' => $step, 'processWindow' => null, 'window' => null];
		try
		{
			if ($this->isGuestConfigCurrent !== null)
			{
				$isCurrent = ($this->isGuestConfigCurrent)() === true;
			}
			else
			{
				$context['processWindow'] = self::readGuestConfigWindow();
				$context['window'] = TrackingSettingsService::readAttributionWindow();
				$isCurrent = $context['processWindow'] === $context['window'];
			}
		}
		catch (Throwable $exception)
		{
			$isCurrent = false;
			$context['exception'] = $exception;
		}
		if ($isCurrent)
		{
			return;
		}

		$this->getLogger()->warning(
			'The step {step} of the tracking scripts was built with the attribution window {processWindow} the'
			. ' process had read before the write of {window}; it is left to the agent.',
			$context,
		);
		$this->deferStep($step);
	}

	/** @return mixed the window the configuration of the guest script carries in this process */
	private static function readGuestConfigWindow(): mixed
	{
		$config = Extension::getConfig(self::GUEST_EXTENSION);

		return $config['options']['webpacker']['properties']['lifespan'] ?? null;
	}

	private function deferStep(string $step): void
	{
		$agent = self::AGENTS_OF_STEPS[$step] ?? null;
		if ($agent === null)
		{
			return;
		}

		try
		{
			$isDeferred = $this->defer !== null
				? ($this->defer)($agent)
				: self::addAgent($agent, self::REBUILD_AGENT_DELAY)
			;
		}
		catch (Throwable $exception)
		{
			$this->getLogger()->error(
				'The deferred rebuild {agent} of the tracking scripts was not scheduled: {message}',
				['agent' => $agent, 'message' => $exception->getMessage(), 'exception' => $exception],
			);

			return;
		}

		if ($isDeferred === false)
		{
			$this->getLogger()->error(
				'The deferred rebuild {agent} of the tracking scripts was not scheduled.',
				['agent' => $agent],
			);
		}
	}

	private static function buildOfLegacy(string $step): mixed
	{
		return match ($step)
		{
			self::STEP_TRACKER => CallTracker::rebuildEnabled(),
			self::STEP_TRACKER_BUILD => CallTracker::rebuild(1),
			self::STEP_GUEST => Guest::instance()->build(),
			self::STEP_BUTTON_SCRIPTS => self::addAgent(self::AGENT_BUTTON_SCRIPTS, 0),
		};
	}

	/**
	 * The agent is added the way the screens and the updaters of the module add it; an agent already waiting is
	 * kept, so a series of failures leaves one of it.
	 */
	private static function addAgent(string $agent, int $delay): bool
	{
		$agentId = \CAgent::AddAgent(
			$agent,
			self::MODULE_ID,
			'N',
			self::AGENT_INTERVAL,
			'',
			'Y',
			\ConvertTimeStamp(time() + \CTimeZone::GetOffset() + $delay, 'FULL'),
			existError: false,
		);

		return (int)$agentId > 0;
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ?? Container::getInstance()->getLogger(self::LOGGER_ID);
	}
}
