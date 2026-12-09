<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\RestException;

/**
 * Saving the observers failed midway: the error carries what was saved, what was removed
 * and what may or may not have been saved.
 */
final class ObserverStorageFailureException extends RestException
{
	public const CODE = 'STORAGE_FAILURE';

	protected const STATUS = \CRestServer::STATUS_INTERNAL;

	/** @var list<int> */
	private readonly array $addedUserIds;
	/** @var list<int> */
	private readonly array $removedUserIds;
	/** @var list<int> */
	private readonly array $uncertainUserIds;

	/**
	 * @param int[] $addedUserIds
	 * @param int[] $removedUserIds
	 * @param int[] $uncertainUserIds
	 */
	public function __construct(array $addedUserIds, array $removedUserIds, array $uncertainUserIds)
	{
		$this->addedUserIds = self::toIds($addedUserIds);
		$this->removedUserIds = self::toIds($removedUserIds);
		$this->uncertainUserIds = self::toIds($uncertainUserIds);

		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return self::CODE;
	}

	public function output(?string $responseLanguage = null): array
	{
		return parent::output($responseLanguage) + [
			'addedUserIds' => $this->addedUserIds,
			'removedUserIds' => $this->removedUserIds,
			'uncertainUserIds' => $this->uncertainUserIds,
		];
	}

	protected function getMessagePhraseCode(): string
	{
		return 'BIZPROC_REST_OBSERVER_STORAGE_FAILURE';
	}

	protected function getClassWithPhrase(): string
	{
		return ObserverRestException::class;
	}

	/**
	 * @param array $ids
	 * @return list<int>
	 */
	private static function toIds(array $ids): array
	{
		return array_values(array_map('intval', $ids));
	}
}
