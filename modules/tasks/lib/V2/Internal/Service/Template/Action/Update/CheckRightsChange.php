<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Action\Update;

use Bitrix\Tasks\Access\Permission\TemplateRightsChangeGuard;
use Bitrix\Tasks\V2\Internal\Exception\Template\ChangeRightsDeniedException;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;

/**
 * The right is asked before the template is written: a refusal must not leave a half-saved template
 * behind. The stored state names both the owner and the current access list, so a request cannot
 * make itself the owner and hand out access in one call.
 */
class CheckRightsChange
{
	public function __construct(
		private readonly UpdateConfig $config,
	)
	{

	}

	public function __invoke(array &$fields, array $fullTemplateData): void
	{
		if (!isset($fields['PERMISSIONS']) || !is_array($fields['PERMISSIONS']))
		{
			return;
		}

		$isChangeRequired = false;
		$isAllowed = TemplateRightsChangeGuard::isChangeAllowed(
			$this->config->getUserId(),
			(int)($fullTemplateData['ID'] ?? 0),
			$fields['PERMISSIONS'],
			$isChangeRequired,
		);

		if (!$isAllowed)
		{
			throw new ChangeRightsDeniedException();
		}

		if (!$isChangeRequired)
		{
			// Keep the no-op decision even if another request changes access before the write.
			unset($fields['PERMISSIONS']);
		}
	}
}
