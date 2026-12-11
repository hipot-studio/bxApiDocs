<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Composition\Marketing;

use Bitrix\Mobile\Internal\Onboarding\Fact\CampaignHistoryFacts;
use Bitrix\Mobile\Internal\Onboarding\Rule\CampaignRuleSet;
use Bitrix\Mobile\Internal\Service\Marketing\Registry;
use Bitrix\Mobile\Internal\Service\Marketing\RegistryFactory;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;
use Psr\Container\ContainerInterface;

final class DefaultRegistryFactory
{
	private readonly RegistryFactory $factory;

	public function __construct(?ContainerInterface $services = null)
	{
		$this->factory = new RegistryFactory($services);
	}

	public function createDefault(?SelectionLog $log = null): Registry
	{
		$section = Registry::sharedSection();
		$section['facts'][] = CampaignHistoryFacts::class;
		array_unshift($section['rules'], CampaignRuleSet::class);

		return $this->factory->fromSection($section, $log);
	}
}
