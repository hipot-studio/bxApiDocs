<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Location\Import;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Delivery\Helper as DeliveryHelper;
use Bitrix\Sale\Location\Import\ImportProcess;

Loc::loadMessages(__FILE__);

final class ImportBootstrapProvider
{
	private const REMOTE_METADATA_CACHE_TTL = 3600;
	private const REMOTE_METADATA_CACHE_DIR = '/crm/location_import/remote_metadata';

	public function get(): array
	{
		$import = $this->newImport();
		$remote = $this->readRemoteValidationData($import, true);

		return [
			'canUseRemote' => $remote['canUseRemote'],
			'locationSets' => $remote['locationSets'],
			'depthLevels' => $remote['depthLevels'],
			'options' => [
				'packs' => [
					[
						'value' => ImportProcess::PACK_STANDARD,
						'name' => Loc::getMessage('CRM_LOCATION_IMPORT_PACK_STANDARD'),
					],
					[
						'value' => ImportProcess::PACK_EXTENDED,
						'name' => Loc::getMessage('CRM_LOCATION_IMPORT_PACK_EXTENDED'),
					],
				],
				'additional' => $remote['additional'],
				'canExcludeCountryDistrict' => $remote['canExcludeCountryDistrict'],
				'timeLimit' => 20,
			],
			'statistics' => $import->getStatisticsAll(),
			'firstImport' => Option::get('sale', 'sale_locationpro_import_performed', '') !== 'Y',
			'csrf' => bitrix_sessid(),
			'actions' => [
				'uploadFile' => 'crm.v2.Location.Import.uploadFile',
				'step' => 'crm.v2.Location.Import.step',
				'statistics' => 'crm.v2.Location.Import.statistics',
			],
		];
	}

	public function getRemoteValidationData(): array
	{
		return $this->readRemoteValidationData(null, false);
	}

	private function newImport(): ImportProcess
	{
		$import = new ImportProcess([
			'INITIAL_TIME' => 0,
			'ONLY_DELETE_ALL' => false,
			'USE_LOCK' => true,
			'REQUEST' => [],
			'LANGUAGE_ID' => LANGUAGE_ID,
		]);
		$import->turnOffCache();

		return $import;
	}

	private function readRemoteValidationData(?ImportProcess $import, bool $refresh): array
	{
		$canUseRemote = $this->isRemoteAllowed();
		$locationSets = [];
		$depthLevels = [];
		if ($canUseRemote)
		{
			try
			{
				$metadata = $this->readRemoteMetadata($import, $refresh);
				$locationSets = $metadata['locationSets'];
				$depthLevels = $metadata['depthLevels'];
				if ($locationSets === [] || $depthLevels === [])
				{
					$canUseRemote = false;
					$locationSets = [];
					$depthLevels = [];
				}
			}
			catch (\Throwable $exception)
			{
				$canUseRemote = false;
				$locationSets = [];
				$depthLevels = [];
			}
		}

		return [
			'canUseRemote' => $canUseRemote,
			'locationSets' => $locationSets,
			'depthLevels' => $depthLevels,
			'additional' => $canUseRemote ? $this->getAdditionalOptions() : [],
			'canExcludeCountryDistrict' => $canUseRemote && in_array(LANGUAGE_ID, ['ru', 'ua', 'de'], true),
		];
	}

	private function readRemoteMetadata(?ImportProcess $import, bool $refresh): array
	{
		$region = Application::getInstance()->getLicense()->getRegion();
		$processClass = (new \ReflectionClass(ImportProcess::class))->getName();
		$cacheId = 'remote_metadata.v1.' . hash('sha256', implode(':', [LANGUAGE_ID, $region, $processClass]));
		$cache = Cache::createInstance();
		if ($refresh)
		{
			$metadata = $this->buildRemoteMetadata($import ?? $this->newImport());
			if ($metadata['locationSets'] === [] || $metadata['depthLevels'] === [])
			{
				return $metadata;
			}
			$cache->clean($cacheId, self::REMOTE_METADATA_CACHE_DIR);
			if ($cache->startDataCache(self::REMOTE_METADATA_CACHE_TTL, $cacheId, self::REMOTE_METADATA_CACHE_DIR))
			{
				$cache->endDataCache($metadata);
			}

			return $metadata;
		}
		if ($cache->initCache(self::REMOTE_METADATA_CACHE_TTL, $cacheId, self::REMOTE_METADATA_CACHE_DIR))
		{
			return $cache->getVars();
		}

		$cacheStarted = $cache->startDataCache();
		try
		{
			$metadata = $this->buildRemoteMetadata($import ?? $this->newImport());
			if ($cacheStarted)
			{
				if ($metadata['locationSets'] === [] || $metadata['depthLevels'] === [])
				{
					$cache->abortDataCache();
				}
				else
				{
					$cache->endDataCache($metadata);
				}
			}

			return $metadata;
		}
		catch (\Throwable $exception)
		{
			if ($cacheStarted)
			{
				$cache->abortDataCache();
			}
			throw $exception;
		}
	}

	private function buildRemoteMetadata(ImportProcess $import): array
	{
		$locationSets = $this->makeTree($import->getRemoteLayout());
		$depthLevels = [];
		foreach ($import->getTypeLevels() as $level => $data)
		{
			$depthLevels[] = [
				'value' => (int)$level,
				'name' => (string)$data['NAMES'],
				'types' => array_values($data['TYPES']),
				'default' => (bool)$data['DEFAULT'],
			];
		}

		return ['locationSets' => $locationSets, 'depthLevels' => $depthLevels];
	}

	private function isRemoteAllowed(): bool
	{
		$region = Application::getInstance()->getLicense()->getRegion();
		$isSiteManagementOnly = !Loader::includeModule('bitrix24') && !Loader::includeModule('intranet');

		return in_array($region, ['ru', 'by', 'kz'], true) || $isSiteManagementOnly;
	}

	private function getAdditionalOptions(): array
	{
		$options = [
			['value' => 'ZIP', 'name' => Loc::getMessage('CRM_LOCATION_IMPORT_EXTRA_ZIP')],
		];
		if (LANGUAGE_ID === 'ru' && DeliveryHelper::getPortalZone() !== 'ua')
		{
			$options[] = [
				'value' => 'YAMARKET',
				'name' => Loc::getMessage('CRM_LOCATION_IMPORT_EXTRA_YAMARKET'),
			];
		}
		$options[] = [
			'value' => 'BX_ISO_3166_NUMERIC',
			'name' => Loc::getMessage('CRM_LOCATION_IMPORT_EXTRA_ISO_3166_NUMERIC'),
		];

		return $options;
	}

	private function makeTree(array $layout): array
	{
		$promotedCodes = ['0000000001' => true, '0000000276' => true, '0000028023' => true];
		$world = [];
		foreach ($layout[''] ?? [] as $key => $item)
		{
			$code = (string)($item['CODE'] ?? '');
			if ($code !== '' && !isset($promotedCodes[$code]))
			{
				$world[$code] = $item;
				unset($layout[''][$key]);
			}
		}
		if ($world !== [])
		{
			$layout['WORLD'] = $world;
			$layout[''][] = [
				'CODE' => 'WORLD',
				'NAME' => [mb_strtoupper(LANGUAGE_ID) => ['NAME' => Loc::getMessage('CRM_LOCATION_IMPORT_WORLD_CATEGORY')]],
			];
		}

		$visited = [];
		$nodes = $this->makeChildren($layout, '', $visited);
		$order = ['0000000001' => 0, '0000000276' => 1, '0000028023' => 2, '' => 3];
		usort($nodes, static fn (array $a, array $b): int => $order[$a['code']] <=> $order[$b['code']]);

		return $nodes;
	}

	private function makeChildren(array $layout, string $parentCode, array &$visited): array
	{
		$nodes = [];
		foreach ($layout[$parentCode] ?? [] as $item)
		{
			$code = (string)($item['CODE'] ?? '');
			if ($code === '' || isset($visited[$code]))
			{
				continue;
			}
			$visited[$code] = true;
			$name = $item['NAME'][mb_strtoupper(LANGUAGE_ID)]['NAME']
				?? $item['NAME']['EN']['NAME']
				?? $code;
			$nodes[] = [
				'code' => $code === 'WORLD' ? '' : $code,
				'name' => (string)$name,
				'children' => $this->makeChildren($layout, $code, $visited),
			];
		}
		usort($nodes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

		return $nodes;
	}
}
