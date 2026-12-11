<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity\Todo;

/**
 * The files a to-do is to have after a write: the stored ones it keeps, by the id of the element of its storage,
 * and the new ones, by the token of their upload. A stored file named in neither list is removed.
 */
final class TodoFilesData
{
	/** @var int[] */
	private readonly array $keptIds;

	/** @var string[] */
	private readonly array $uploadTokens;

	/**
	 * @param int[] $keptIds
	 * @param string[] $uploadTokens
	 */
	public function __construct(array $keptIds = [], array $uploadTokens = [])
	{
		$this->keptIds = array_values(array_unique(array_map('intval', $keptIds)));
		$this->uploadTokens = array_values(array_unique(array_map('strval', $uploadTokens)));
	}

	/**
	 * @return int[]
	 */
	public function getKeptIds(): array
	{
		return $this->keptIds;
	}

	/**
	 * @return string[]
	 */
	public function getUploadTokens(): array
	{
		return $this->uploadTokens;
	}
}
