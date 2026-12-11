<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Access\Binding;

use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\Bindings;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Internal\Service\Binding\SourceCatalog;
use Bitrix\Crm\V2\Public\OwnerType;

final class AccessPolicy
{
	public function __construct(
		private readonly SourceCatalog $catalog = new SourceCatalog(),
	)
	{
	}

	public function assertManage(int $actor): void
	{
		if ($actor <= 0 || !Container::getInstance()->getUserPermissions($actor)->isCrmAdmin())
		{
			throw new RuleViolation('PERMISSION_DENIED');
		}
		if (!Feature::enabled(Bindings::class))
		{
			throw new RuleViolation('FEATURE_DISABLED');
		}
	}

	public function assertReadType(int $actor, int $type): void
	{
		if ($actor <= 0)
		{
			throw new RuleViolation('PERMISSION_DENIED');
		}
		if (!$this->catalog->contains($type))
		{
			throw new RuleViolation(OwnerType::isPossibleSmartProcessTypeId($type)
				? 'TYPE_NOT_FOUND' : 'UNSUPPORTED_TYPE');
		}
		$permissions = Container::getInstance()->getUserPermissions($actor)->entityType();
		if (!$permissions->canReadItems($type) && !$permissions->canAddItems($type))
		{
			throw new RuleViolation('PERMISSION_DENIED');
		}
	}
}
