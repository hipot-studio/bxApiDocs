<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Location\Import;

use Bitrix\Main\Config\Option;
use Bitrix\Sale\Location\Admin\LocationHelper;
use Bitrix\Sale\Location\Import\ImportProcess;
use Bitrix\Sale\Location\Search\Finder;

final class ImportProcessAdapter
{
	private string $executedStage = '';

	public function getExecutedStage(): string
	{
		return $this->executedStage;
	}

	public function buildOptions(array $request, bool $onlyDeleteAll, int $initialTime = 0): array
	{
		return [
			'INITIAL_TIME' => $initialTime > 0 ? $initialTime : time(),
			'ONLY_DELETE_ALL' => $onlyDeleteAll,
			'USE_LOCK' => true,
			'REQUEST' => $request,
			'LANGUAGE_ID' => LANGUAGE_ID,
		];
	}

	public function uploadFile(): void
	{
		$import = new ImportProcess($this->buildOptions([], false));
		$import->saveUserFile('IMPORT_FILE');
		(new ImportFileNormalizer())->normalize(
			$_SESSION[ImportProcess::USER_FILE_DIRECTORY_SESSION_KEY] . '/' . ImportProcess::USER_FILE_TEMP_NAME,
		);
	}

	public function step(array $request, bool $onlyDeleteAll, bool $firstStep, int $initialTime = 0): array
	{
		$import = new ImportProcess($this->buildOptions($request, $onlyDeleteAll, $initialTime));
		if ($firstStep)
		{
			$import->reset();
		}

		$this->executedStage = $import->getStageCode();
		@set_time_limit(0);
		$percent = (int)$import->performStage();
		$done = $percent >= 100;
		$nextStage = $done ? '' : $import->getStageCode();
		$statistics = [];

		if ($done)
		{
			$import->logFinalResult();
			$statistics = $import->getStatisticsAll();
			Finder::setIndexInvalid();
			LocationHelper::deleteInformer('SALE_LOCATIONPRO_DATABASE_FAILURE');
			$GLOBALS['CACHE_MANAGER']->ClearByTag('sale-location-data');
			if ($onlyDeleteAll || !empty($request['OPTIONS']['DROP_ALL']))
			{
				Option::set('sale', 'sale_locationpro_import_performed', 'Y');
			}
		}

		return [
			'percent' => $percent,
			'executedStage' => $this->executedStage,
			'nextStage' => $nextStage,
			'done' => $done,
			'statistics' => $statistics,
		];
	}

	public function statistics(): array
	{
		$import = new ImportProcess($this->buildOptions([], false));

		return $import->getStatisticsAll();
	}
}
