<?php

declare(strict_types=1);

namespace Bitrix\Landing\Integration\AiAssistant\UseCase;

use Bitrix\Landing\Copilot\Data\Site as CopilotSiteData;
use Bitrix\Landing\Copilot\Generation;
use Bitrix\Landing\Copilot\Generation\Scenario\ChangeAiSite;
use Bitrix\Landing\Copilot\Generation\Scenario\ChangeAiSiteSelectedElement;
use Bitrix\Landing\Copilot\Generation\Scenario\ChangeAiSiteState;
use Bitrix\Landing\Copilot\Manager as CopilotManager;
use Bitrix\Landing\Copilot\Services\CreateAiSiteChecker;
use Bitrix\Landing\Integration\AiAssistant\AiSiteChangeGenerationHelper;
use Bitrix\Landing\Integration\AiAssistant\AiSiteGenerationHelper;
use Bitrix\Landing\Integration\AiAssistant\Dto\AiSiteChatAvailabilityResult;
use Bitrix\Landing\Integration\AiAssistant\Dto\ChangeAiSiteDto;
use Bitrix\Landing\Integration\AiAssistant\Dto\FailedGenerationContextDto;
use Bitrix\Landing\Integration\AiAssistant\Exception\AiSiteModeDisabledException;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteEditOrigin;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteModeGuard;
use Bitrix\Landing\Integration\AiAssistant\Service\AiSiteRuntimeAvailabilityGuard;
use Bitrix\Landing\Markup\MarkupPage;
use Bitrix\Landing\Metrika;
use Bitrix\Main\Loader;

class ChangeAiSiteHandler
{
	private const MESSAGE_INVALID_PAGE_ID = 'Page id is required to start page change generation.';
	private const MESSAGE_EMPTY_BRIEF = 'Brief lines are required to start page change generation.';
	private const ERROR_AI_SITE_REQUIRED = 'AI_SITE_REQUIRED';
	private const MESSAGE_AI_SITE_REQUIRED = 'AI site changes are available only for AI-created landing sites.';
	private const ERROR_MARKUP_PAGE_NOT_SUPPORTED = 'MARKUP_PAGE_NOT_SUPPORTED';
	private const MESSAGE_MARKUP_PAGE_NOT_SUPPORTED =
		'This page is a custom markup page, the legacy AI page change is not available for it.';
	private const MESSAGE_AI_MODULE_UNAVAILABLE = 'AI module is unavailable.';
	private const MESSAGE_START_FAILED = 'Failed to start page change generation.';
	private const MESSAGE_FINISHED_WITHOUT_PAGE = 'Page change generation finished without final page identifier.';
	private const MESSAGE_COMPLETED = 'Page change generation completed.';
	private const MESSAGE_QUEUED = 'Page change generation is queued.';
	private const MESSAGE_QUEUED_FOR_RETRY = 'Page change generation is queued for retry.';
	private const MESSAGE_RUNNING = 'Page change generation is running.';

	public function handle(ChangeAiSiteDto $dto, int $userId): array
	{
		$this->assertLegacyModeSelected();

		$this->validateInput($dto);

		if (!$this->isAiSitesEnabled())
		{
			throw new \RuntimeException('AI sites are disabled.');
		}

		$this->assertSitesAiProductAvailable();

		$this->assertAiCreatedLanding($dto->pageId);

		$this->assertNotMarkupLanding($dto->pageId);

		if (!$this->includeAiModule())
		{
			throw new \RuntimeException(self::MESSAGE_AI_MODULE_UNAVAILABLE);
		}

		$editOrigin = new AiSiteEditOrigin();
		$editOrigin->assertCompatible();
		$generation = $this->createGeneration($dto, $userId);
		$editOrigin->captureGenerationContext($generation, $userId, $dto->pageId);

		// The start is the first saved effect: the selection is asked again right before it.
		$this->assertLegacyModeSelected();

		$started = $generation->execute();
		$jobId = (string)($generation->getId() ?? '');
		if ($jobId === '')
		{
			throw new \RuntimeException(self::MESSAGE_START_FAILED);
		}

		return $this->buildStartResponse($generation, $jobId, $dto->pageId, $started);
	}

	private function validateInput(ChangeAiSiteDto $dto): void
	{
		if ($dto->pageId <= 0)
		{
			throw new \InvalidArgumentException(self::MESSAGE_INVALID_PAGE_ID);
		}

		if ($dto->briefLines === [])
		{
			throw new \InvalidArgumentException(self::MESSAGE_EMPTY_BRIEF);
		}
	}

	protected function includeAiModule(): bool
	{
		return Loader::includeModule('ai');
	}

	protected function isAiSitesEnabled(): bool
	{
		return CopilotManager::isAiSitesEnabled();
	}

	protected function checkSitesAiProductAvailability(): AiSiteChatAvailabilityResult
	{
		return $this->getAiSiteRuntimeAvailabilityGuard()->checkProductAvailability();
	}

	protected function getAiSiteRuntimeAvailabilityGuard(): AiSiteRuntimeAvailabilityGuard
	{
		return new AiSiteRuntimeAvailabilityGuard();
	}

	private function assertSitesAiProductAvailable(): void
	{
		$availability = $this->checkSitesAiProductAvailability();
		if ($availability->isAvailable())
		{
			return;
		}

		throw new \RuntimeException(
			'AI sites are unavailable: ' . $availability->getReasonCodeOrDefault('unknown'),
		);
	}

	private function assertAiCreatedLanding(int $landingId): void
	{
		if ($this->isAiCreatedLanding($landingId))
		{
			return;
		}

		throw new \RuntimeException(
			self::ERROR_AI_SITE_REQUIRED . ': ' . self::MESSAGE_AI_SITE_REQUIRED,
		);
	}

	protected function isAiCreatedLanding(int $landingId): bool
	{
		return (new CreateAiSiteChecker())->isLandingCreated($landingId);
	}

	/**
	 * A markup package page is refused here, before the generation exists: the scenario refuses it
	 * as well, but only by a step of a generation that is already saved.
	 */
	private function assertNotMarkupLanding(int $landingId): void
	{
		if (!$this->isMarkupLanding($landingId))
		{
			return;
		}

		throw new \RuntimeException(
			self::ERROR_MARKUP_PAGE_NOT_SUPPORTED . ': ' . self::MESSAGE_MARKUP_PAGE_NOT_SUPPORTED,
		);
	}

	protected function isMarkupLanding(int $landingId): bool
	{
		return MarkupPage::isMarkupLanding($landingId);
	}

	/**
	 * @throws AiSiteModeDisabledException
	 */
	private function assertLegacyModeSelected(): void
	{
		(new AiSiteModeGuard())->assertModeSelected(CopilotManager::AI_SITES_MODE_LEGACY);
	}

	protected function resolveSiteIdByPageId(int $pageId): int
	{
		return AiSiteChangeGenerationHelper::resolveSiteIdByPageId($pageId);
	}

	protected function createBaseGeneration(): Generation
	{
		return (new Generation())
			->setSiteData(new CopilotSiteData())
		;
	}

	protected function createGeneration(ChangeAiSiteDto $dto, int $userId): Generation
	{
		$selectedElementContext = $this->resolveSelectedElementContext($dto->selectedElement);
		$scenario = $selectedElementContext !== []
			? new ChangeAiSiteSelectedElement()
			: new ChangeAiSite()
		;

		$generation = $this->createBaseGeneration()
			->setAuthorId($userId)
			->setScenario($scenario)
		;
		ChangeAiSiteState::setInput($generation, [
			'landingId' => $dto->pageId,
			'input' => $dto->briefLines,
		]);

		if ($selectedElementContext !== [])
		{
			ChangeAiSiteState::setSelectedElementContext($generation, $selectedElementContext);
		}

		return $generation;
	}

	private function resolveSelectedElementContext(array $selectedElement): array
	{
		$blockId = (int)($selectedElement['blockId'] ?? 0);
		$selector = trim((string)($selectedElement['selector'] ?? ''));

		if ($blockId <= 0 || $selector === '')
		{
			return [];
		}

		$context = [
			'blockId' => $blockId,
			'selector' => $selector,
		];

		$fingerprint = trim((string)($selectedElement['fingerprint'] ?? ''));
		if ($fingerprint !== '')
		{
			$context['fingerprint'] = $fingerprint;
		}

		return $context;
	}

	private function buildStartResponse(Generation $generation, string $jobId, int $requestedPageId, bool $started): array
	{
		$pageId = AiSiteChangeGenerationHelper::extractPageId($generation);
		$pageId = $pageId > 0 ? $pageId : max(0, $requestedPageId);
		$siteId = AiSiteChangeGenerationHelper::extractSiteId($generation);

		// The terminal answer is decided by the same predicate the run itself decides the agent by: an
		// Error mark that never reached the database leaves the step executable, so the generation keeps
		// an executor and is going to continue.
		if ($generation->isErrorPersisted())
		{
			// A failure before step 40 knows the page but not the site: DTO-02 wants both real.
			$siteId = $siteId > 0 ? $siteId : $this->resolveSiteIdByPageId($pageId);

			// Resolve the errored step and its blocking verdict once, as one context: the reason text
			// and the classification both need them, and each would otherwise repeat the read.
			$failedContext = FailedGenerationContextDto::forChangeGeneration($generation);

			return AiSiteChangeGenerationHelper::buildFailedResponse(
				generation: $generation,
				jobId: $jobId,
				pageId: $pageId,
				siteId: $siteId,
				error: AiSiteChangeGenerationHelper::resolveFailureMessage($generation, $failedContext),
				failure: AiSiteChangeGenerationHelper::resolveFailure($generation, $failedContext),
			);
		}

		if (!$generation->isFinished())
		{
			if (!$started)
			{
				$step = $generation->getStep() ?? 0;
				$message = $step > 0
					? self::MESSAGE_QUEUED_FOR_RETRY
					: self::MESSAGE_QUEUED
				;

				return $this->buildRunningResponse($generation, $jobId, $pageId, $siteId, $message);
			}

			return $this->buildRunningResponse($generation, $jobId, $pageId, $siteId, self::MESSAGE_RUNNING);
		}

		if ($pageId <= 0)
		{
			return AiSiteChangeGenerationHelper::buildFailedResponse(
				generation: $generation,
				jobId: $jobId,
				pageId: $pageId,
				siteId: $siteId,
				error: self::MESSAGE_FINISHED_WITHOUT_PAGE,
				failure: AiSiteGenerationHelper::buildFailure(
					AiSiteGenerationHelper::ERROR_TYPE_TECHNICAL,
					null,
					Metrika\Statuses::Error->value,
				),
			);
		}

		return $this->buildCompletedResponse($generation, $jobId, $pageId, $siteId);
	}

	private function buildRunningResponse(Generation $generation, string $jobId, int $pageId, int $siteId, string $message): array
	{
		return AiSiteChangeGenerationHelper::buildStatusResponse(
			jobId: $jobId,
			status: 'running',
			pageId: $pageId,
			message: $message,
			changeResult: AiSiteChangeGenerationHelper::extractResultState($generation),
			siteId: $siteId,
		);
	}

	private function buildCompletedResponse(Generation $generation, string $jobId, int $pageId, int $siteId): array
	{
		return AiSiteChangeGenerationHelper::buildStatusResponse(
			jobId: $jobId,
			status: 'completed',
			pageId: $pageId,
			message: self::MESSAGE_COMPLETED,
			changeResult: AiSiteChangeGenerationHelper::extractResultState($generation),
			siteId: $siteId,
			changeSummary: AiSiteChangeGenerationHelper::extractChangeSummary($generation),
		);
	}
}
