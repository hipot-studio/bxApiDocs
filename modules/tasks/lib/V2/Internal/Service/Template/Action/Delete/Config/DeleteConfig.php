<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Action\Delete\Config;


class DeleteConfig
{
	private int $userId;
	private bool $unsafeDelete;
	private bool $deleteSubTemplates;
	private bool $recyclebinDelete;
	private RuntimeData $runtimeData;

	public function __construct(
		int $userId,
		bool $unsafeDelete = false,
		bool $deleteSubTemplates = false,
		RuntimeData $runtime = new RuntimeData(),
		bool $recyclebinDelete = false,
	)
	{
		$this->userId = $userId;
		$this->unsafeDelete = $unsafeDelete;
		$this->deleteSubTemplates = $deleteSubTemplates;
		$this->recyclebinDelete = $recyclebinDelete;
		$this->runtimeData = $runtime;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function isUnsafeDelete(): bool
	{
		return $this->unsafeDelete;
	}

	public function isDeleteSubTemplates(): bool
	{
		return $this->deleteSubTemplates;
	}

	public function isRecyclebinDelete(): bool
	{
		return $this->recyclebinDelete;
	}

	public function getRuntime(): RuntimeData
	{
		return $this->runtimeData;
	}
}
