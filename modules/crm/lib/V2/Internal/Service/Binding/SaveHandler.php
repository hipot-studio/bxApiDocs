<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Access\Binding\AccessPolicy;
use Bitrix\Crm\V2\Internal\Entity\Binding\Binding;

final class SaveHandler
{
	public function __construct(
		private readonly AccessPolicy $access,
		private readonly MutationService $mutation,
	)
	{
	}

	public function handle(?int $id, Binding $next, int $actor): Binding
	{
		$this->access->assertManage($actor);

		return $this->mutation->save($id, $next);
	}
}
