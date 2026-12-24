<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Dto\ModuleTriggerDto;
use Bitrix\AiAssistant\Trigger\Enum\ModulesEnum;
use Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;

class ModuleRepository
{
	/**
	 * @param int[] $triggerIds
	 * @return list<array{TRIGGER_ID:string, MODULE:string, URL:string|null}>
	 */
	public function getModulesByTriggerIds(array $triggerIds, ModulesEnum $module): array
	{
		if ($triggerIds === [])
		{
			return [];
		}

		$condition = (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->where('MODULE', '=', $module->value)
		;

		if ($module !== ModulesEnum::ALL)
		{
			$condition->where('MODULE', '=', ModulesEnum::ALL->value);
		}

		return ModuleTriggerTable::query()
			->setSelect([
				'TRIGGER_ID',
				'MODULE',
				'URL',
			])
			->whereIn('TRIGGER_ID', $triggerIds)
			->where($condition)
			->setOrder('TRIGGER_ID')
			->fetchAll();
	}


	/**
	 * @param ModuleTriggerDto[] $moduleTriggerDto
	 * @return void
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function add(int $triggerId, array $moduleTriggerDto): void
	{
		$data = $this->getModulesData($triggerId, $moduleTriggerDto);

		if (!empty($data))
		{
			ModuleTriggerTable::addMulti($data, true);
		}
	}

	/**
	 * @throws ArgumentException
	 */
	public function deleteByTriggerId(int $triggerId): void
	{
		ModuleTriggerTable::deleteByFilter(['TRIGGER_ID' => $triggerId]);
	}

	/**
	 * @param int $triggerId
	 * @param ModuleTriggerDto[] $modules
	 * @return array
	 */
	protected function getModulesData(int $triggerId, array $modules): array
	{
		if (empty($triggerId) || empty($modules))
		{
			return [];
		}

		$result = [];
		foreach ($modules as $module)
		{
			$result[] = [
				'TRIGGER_ID' => $triggerId,
				'MODULE' => $module->module->value,
				'URL' => $module->url,
			];
		}

		return $result;
	}
}
