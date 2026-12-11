<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Access\Binding\AccessPolicy;

final class DeleteHandler
{
	public function __construct(
		private readonly AccessPolicy $access,
		private readonly MutationService $mutation,
	)
	{
	}

	public function handle(int $id, int $actor): void
	{
		$this->access->assertManage($actor);
		$this->mutation->delete($id);
	}
}
