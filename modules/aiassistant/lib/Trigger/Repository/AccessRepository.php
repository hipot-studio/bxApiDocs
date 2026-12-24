<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\UserAccessTable;
use Bitrix\Main\ORM\Query\Query;

class AccessRepository
{
	private const CODE_ALL_USER = 'UA';
	private const PROVIDER_ID_FOR_CHAT = 'imchat';

	public function __construct(
		protected UserGroupAccessRepository $userAccessRepository
	)
	{
	}

	/**
	 * @param int $triggerId
	 * @param array $codes
	 * @return void
	 * @throws ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function add(int $triggerId, array $codes): void
	{
		if (empty($triggerId) || empty($codes))
		{
			return;
		}

		$data = [];
		foreach ($codes as $code)
		{
			$data[] = [
				'TRIGGER_ID' => $triggerId,
				'ACCESS_CODE' => $code,
			];
		}

		AccessTriggerTable::addMulti($data, true);
	}

	/**
	 * @throws ArgumentException
	 */
	public function deleteByTriggerId(int $triggerId): void
	{
		AccessTriggerTable::deleteByFilter(['TRIGGER_ID' => $triggerId]);
	}

	/**
	 * @return string[]
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 * @throws ArgumentException
	 */
	public function getCodesByTriggerId(int $triggerId): array
	{
		if ($triggerId <= 0)
		{
			return [];
		}

		$rows = AccessTriggerTable::query()
			->setSelect(['ACCESS_CODE'])
			->where('TRIGGER_ID', $triggerId)
			->fetchAll();

		return array_column($rows, 'ACCESS_CODE');
	}

	public function getCodesForUserGroup(int $userId): Query
	{
		$conditionTree = (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->whereIn(
				'ACCESS_CODE',
				UserAccessTable::query()
					->setSelect(['ACCESS_CODE'])
					->where('USER_ID', $userId)
					->whereNot('PROVIDER_ID', static::PROVIDER_ID_FOR_CHAT)
			);

		$allCodes = [static::CODE_ALL_USER];
		$codes = $this->userAccessRepository->getCodesForUserGroup($userId);
		if (!empty($codes))
		{
			$codes[] = static::CODE_ALL_USER;
			$allCodes = array_unique($codes);
		}

		$conditionTree->whereIn('ACCESS_CODE', $allCodes);

		return AccessTriggerTable::query()
			->setSelect([
				'TRIGGER_ID'
			])
			->where($conditionTree);
	}

	public function userCanAccess(int $triggerId, int $userId): bool
	{
		$row = $this->getCodesForUserGroup($userId)
			->where('TRIGGER_ID', $triggerId)
			->setLimit(1)
			->fetch();

		return $row !== false;
	}
}
