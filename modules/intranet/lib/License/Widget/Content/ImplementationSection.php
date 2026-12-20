<?php

namespace Bitrix\Intranet\License\Widget\Content;

use Bitrix\Intranet\Internal\Config\Feature\ImplementationSectionFlag;
use Bitrix\Intranet\Internal\Repository\ImplementationSection\PortalStateRepository;
use Bitrix\Main\Config\Feature;

class ImplementationSection extends BaseContent
{
	public function getName(): string
	{
		return 'implementationSection';
	}

	public function isAvailable(): bool
	{
		return Feature::isEnabled(ImplementationSectionFlag::class);
	}

	public function getConfiguration(): array
	{
		return $this->isAvailable()
			? ['isAvailable' => true, 'progress' => (new PortalStateRepository())->load()->getProgress()->toArray()]
			: ['isAvailable' => false];
	}
}
