<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\AiAgent;

use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentResolver;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\ValueObject\ManagedAgentIdentity;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Public\Command\AiAgent\Dto\SystemAiAgentContext;
use Bitrix\Bizproc\Public\Dto\AiAgent\SystemTemplateSetupAvailability;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Main\Config\Option;

/**
 * Whether an entry point to the setup of a system AI agent may be shown to a user.
 *
 * The answer is asked on every render of the surfaces offering the setup, so it is made of cheap checks only:
 * the option, the tariff, the right to create a template and the presence of the source template by its system
 * code. The full resolution of the source, with its graph and dependencies, stays with the launch
 * ({@see SystemTemplateSetupService::prepare()}), which refuses an agent that cannot run.
 */
final class SystemTemplateSetupAvailabilityService
{
	private const BI_DASHBOARD_SYSTEM_CODE = 'bitrix_ai_bi_dashboard';

	private const BI_DASHBOARD_OPTION = 'bitrix_ai_bi_dashboard_available';

	private readonly \Closure $hasSystemSource;

	private readonly \Closure $isSystemAgentEnabled;

	private readonly \Closure $isTariffAvailable;

	public function __construct(
		?SystemAiAgentResolver $resolver = null,
		private readonly TemplateAccessService $templateAccessService = new TemplateAccessService(),
		?\Closure $hasSystemSource = null,
		?\Closure $isSystemAgentEnabled = null,
		?\Closure $isTariffAvailable = null,
	)
	{
		$this->hasSystemSource = $hasSystemSource
			?? static fn(ManagedAgentIdentity $identity): bool => ($resolver ?? new SystemAiAgentResolver())
				->hasSource($identity)
		;
		$this->isSystemAgentEnabled = $isSystemAgentEnabled
			?? static fn(string $systemCode): bool => self::isEnabledByOption($systemCode);
		$this->isTariffAvailable = $isTariffAvailable
			?? static fn(): bool => (new AiAgentsFeature())->isAvailable();
	}

	public function check(string $systemCode, int $userId): SystemTemplateSetupAvailability
	{
		if (
			$userId <= 0
			|| !($this->isSystemAgentEnabled)($systemCode)
			|| !($this->isTariffAvailable)()
			|| !$this->templateAccessService->canCreate($userId)
		)
		{
			return new SystemTemplateSetupAvailability(SystemTemplateSetupAvailability::HIDDEN);
		}

		try
		{
			$identity = ManagedAgentIdentity::create(
				$systemCode,
				new SystemAiAgentContext('bizproc', 'system-setup', 'availability'),
			);
			$hasSource = ($this->hasSystemSource)($identity) === true;
		}
		catch (\Throwable)
		{
			return new SystemTemplateSetupAvailability(SystemTemplateSetupAvailability::HIDDEN);
		}

		return new SystemTemplateSetupAvailability(
			$hasSource ? SystemTemplateSetupAvailability::READY : SystemTemplateSetupAvailability::HIDDEN,
		);
	}

	private static function isEnabledByOption(string $systemCode): bool
	{
		return $systemCode === self::BI_DASHBOARD_SYSTEM_CODE
			&& Option::get('bizproc', self::BI_DASHBOARD_OPTION, 'N') === 'Y';
	}
}
