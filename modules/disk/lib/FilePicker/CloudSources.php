<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker;

use Bitrix\Disk\Config\Feature\DiskPickerCloudSourcesFlag;
use Bitrix\Disk\Document\Contract\CloudImportInterface;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\Document\DocumentHandlersManager;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Main\Config;
use Bitrix\Main\Result;

/**
 * Cloud services of import for the file picker: which of them the user may browse and the items of one level.
 */
final class CloudSources
{
	public const SERVICE_CODES = ['box', 'dropbox', 'office365', 'onedrive', 'yandexdisk'];

	private const IMPORT_FEATURE = 'disk_import_cloud_files';
	private const MAX_PATH_LENGTH = 1024;

	private readonly DocumentHandlersManager $handlers;
	private readonly \Closure $isImportFeatureEnabled;
	private readonly \Closure $releaseSession;
	private readonly FileTypeClassifier $classifier;

	/**
	 * @param \Closure|null $isImportFeatureEnabled (): bool, the tariff check of the cloud import
	 * @param \Closure|null $releaseSession (): void, frees the session of the user before the requests to a cloud
	 * service, which may take tens of seconds; nothing is written to the session after the call
	 */
	public function __construct(
		private readonly int $userId,
		?DocumentHandlersManager $handlers = null,
		?\Closure $isImportFeatureEnabled = null,
		?\Closure $releaseSession = null,
	)
	{
		$this->handlers = $handlers ?? Driver::getInstance()->getDocumentHandlersManager();
		$this->isImportFeatureEnabled = $isImportFeatureEnabled
			?? static fn (): bool => (bool)Bitrix24Manager::isFeatureEnabled(self::IMPORT_FEATURE)
		;
		$this->releaseSession = $releaseSession ?? static function (): void {};
		$this->classifier = new FileTypeClassifier();
	}

	public function isAvailable(): bool
	{
		return
			Config\Feature::isEnabled(
				DiskPickerCloudSourcesFlag::class,
				new Config\Feature\Context($this->userId),
			)
			&& ($this->isImportFeatureEnabled)()
		;
	}

	/**
	 * The catalogue reads the settings of the portal and the local token table only: it neither reaches a cloud
	 * service nor creates a sign-in link.
	 *
	 * @param string $query a part of the title to keep the services of `sources` and `connectable` by;
	 * an empty one keeps them all
	 * @return Result data, each list is list<array{serviceId: string, title: string}>: `sources` - set up on the
	 * portal and connected by the user, `connectable` - set up on the portal, `allServices` - every service of the
	 * import; or an error of the code {@see Error::INVALID_QUERY}
	 */
	public function getSources(string $query = ''): Result
	{
		$result = new Result();
		$query = SourceCatalogueQuery::normalizeQuery($query);
		if ($query === null)
		{
			return $result->addError(Error::create(Error::INVALID_QUERY));
		}

		$sources = [];
		$connectable = [];
		$allServices = [];
		foreach ($this->getHandlers() as $serviceId => $handler)
		{
			$title = (string)$handler::getStorageName();
			$service = [
				'serviceId' => $serviceId,
				'title' => $title,
			];
			$allServices[] = $service;

			if (!$handler->checkAccessibleTokenService() || !SourceCatalogueQuery::matches($title, $query))
			{
				continue;
			}

			$connectable[] = $service;
			if ($handler->hasStoredAccessToken())
			{
				$sources[] = $service;
			}
		}

		return $result->setData([
			'sources' => $sources,
			'connectable' => $connectable,
			'allServices' => $allServices,
		]);
	}

	/**
	 * @return Result data: ['items' => list<array>] or an error of the codes
	 * {@see Error::ACCESS_DENIED}, {@see Error::INVALID_FILTER}, {@see Error::SERVICE_NOT_CONFIGURED},
	 * {@see Error::SERVICE_ERROR}, {@see Error::AUTH_REQUIRED} (custom data ['authUrl' => string])
	 */
	public function listFolder(
		string $serviceId,
		string $path,
		string $folderId,
		array $allowedFileTypes = [],
	): Result
	{
		$result = new Result();

		$handler = $this->getHandlers()[$serviceId] ?? null;
		if ($handler === null || !$this->isValidPath($path))
		{
			return $result->addError(Error::create(Error::ACCESS_DENIED));
		}

		$filterResult = Filter::create(Filter::OBJECT_TYPE_ALL, $allowedFileTypes);
		if (!$filterResult->isSuccess())
		{
			return $result->addErrors($filterResult->getErrors());
		}
		/** @var Filter $filter */
		$filter = $filterResult->getData()['filter'];

		if (!$handler->checkAccessibleTokenService())
		{
			return $result->addError(Error::create(Error::SERVICE_NOT_CONFIGURED));
		}

		// The sign-in link keeps its OAuth state in the session, so it is made while the session is still open:
		// the token may turn out to be revoked only by the answer of the service.
		$authRequiredError = $this->createAuthRequiredError($handler);
		// Getting the token may refresh it at the service, so the session is freed before that as well.
		($this->releaseSession)();

		if (!$handler->queryAccessToken()->hasAccessToken() || $handler->isRequiredAuthorization())
		{
			return $result->addError($authRequiredError);
		}

		$items = $handler->listFolder($path, $folderId);
		if (!\is_array($items))
		{
			return $result->addError(
				$handler->isRequiredAuthorization()
					? $authRequiredError
					: Error::create(Error::SERVICE_ERROR)
			);
		}

		return $result->setData(['items' => $this->normalizeItems($items, $filter)]);
	}

	/**
	 * @return array<string, DocumentHandler&CloudImportInterface> in the order of the import list
	 */
	private function getHandlers(): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$handlers = [];
		foreach ($this->handlers->getHandlersForImport() as $code => $handler)
		{
			$code = (string)$code;
			if (\in_array($code, self::SERVICE_CODES, true) && $handler instanceof CloudImportInterface)
			{
				$handlers[$code] = $handler;
			}
		}

		return $handlers;
	}

	private function isValidPath(string $path): bool
	{
		return
			str_starts_with($path, '/')
			&& mb_strlen($path) <= self::MAX_PATH_LENGTH
			&& !str_contains($path, "\0")
		;
	}

	private function createAuthRequiredError(DocumentHandler $handler): Error
	{
		$authUrl = $handler->getUrlForAuthorizeInTokenService('opener');
		if (!\is_string($authUrl) || $authUrl === '')
		{
			return Error::create(Error::SERVICE_ERROR);
		}

		return Error::create(Error::AUTH_REQUIRED, '', ['authUrl' => $authUrl]);
	}

	private function normalizeItems(array $items, Filter $filter): array
	{
		$normalized = [];
		foreach ($items as $item)
		{
			// The client drops the whole level on a row without an id or a name, so such a row is skipped here.
			if (
				\is_array($item)
				&& $this->isFilledScalar($item['id'] ?? null)
				&& $this->isFilledScalar($item['name'] ?? null)
			)
			{
				$normalized[] = $this->normalizeItem($item, $filter);
			}
		}

		usort(
			$normalized,
			static fn (array $a, array $b): int =>
				($b['isFolder'] <=> $a['isFolder']) ?: strnatcasecmp($a['name'], $b['name'])
		);

		return $normalized;
	}

	private function isFilledScalar(mixed $value): bool
	{
		return \is_scalar($value) && (string)$value !== '';
	}

	private function normalizeItem(array $item, Filter $filter): array
	{
		$name = (string)$item['name'];
		$updateTime = (int)($item['modifyDateInt'] ?? 0);
		$normalized = [
			'id' => (string)$item['id'],
			'name' => $name,
			'isFolder' => ($item['type'] ?? '') === 'folder',
			'size' => null,
			'extension' => null,
			'fileType' => null,
			'updateTime' => $updateTime > 0 ? $updateTime : null,
			'selectable' => false,
		];

		if ($normalized['isFolder'])
		{
			return $normalized;
		}

		$extension = mb_strtolower((string)($item['ext'] ?? getFileExtension($name)));
		$fileType = $this->classifier->classifyByName($name);

		$normalized['size'] = is_numeric($item['sizeInt'] ?? null) ? (int)$item['sizeInt'] : null;
		$normalized['extension'] = $extension !== '' ? $extension : null;
		$normalized['fileType'] = $fileType;
		$normalized['selectable'] = \in_array($fileType, $filter->getEffectiveFileTypes(), true);

		return $normalized;
	}
}
