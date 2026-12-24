<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Adapter;

use Bitrix\Rest\Internal\Entity\Integration\Integration;

interface ComponentAdapterInterface
{
	public function prepare(): void;

	public function save(Integration $integration): void;

	public function remove(Integration $integration): void;
}
