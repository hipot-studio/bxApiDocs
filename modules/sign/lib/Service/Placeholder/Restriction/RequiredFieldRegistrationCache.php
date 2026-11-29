<?php

namespace Bitrix\Sign\Service\Placeholder\Restriction;

use Bitrix\Main;
use Bitrix\Sign\Contract\Util\Cache;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\BlankRepository;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\BlockParty;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Util\MainCache;

class RequiredFieldRegistrationCache
{
	private const VERSION = 2;
	private const TTL = 3600;
	private readonly Cache $cache;
	private readonly DocumentRepository $documentRepository;
	private readonly BlankRepository $blankRepository;
	private readonly BlockRepository $blockRepository;
	private readonly RequiredFieldDescriptorResolver $descriptorResolver;
	private readonly \Closure $regionResolver;
	private readonly Main\Data\Storage\PersistentStorageInterface $generationStorage;
	private readonly Main\DB\Connection $connection;
	private readonly Main\Data\ConnectionPool $connectionPool;

	public function __construct(
		?Cache $cache = null,
		?DocumentRepository $documentRepository = null,
		?BlankRepository $blankRepository = null,
		?BlockRepository $blockRepository = null,
		?RequiredFieldDescriptorResolver $descriptorResolver = null,
		?\Closure $regionResolver = null,
		?Main\Data\Storage\PersistentStorageInterface $generationStorage = null,
		?Main\DB\Connection $connection = null,
		?Main\Data\ConnectionPool $connectionPool = null,
	)
	{
		$container = Container::instance();
		$this->cache = $cache ?? new MainCache('placeholder_registration');
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->blankRepository = $blankRepository ?? $container->getBlankRepository();
		$this->blockRepository = $blockRepository ?? $container->getBlockRepository();
		$this->descriptorResolver = $descriptorResolver ?? new RequiredFieldDescriptorResolver();
		$this->regionResolver = $regionResolver ?? static fn(): string => ScenarioContext::resolveRegion();
		$this->generationStorage = $generationStorage
			?? Main\DI\ServiceLocator::getInstance()->get(Main\Data\Storage\PersistentStorageInterface::class);
		$this->connection = $connection ?? Main\Application::getConnection();
		$this->connectionPool = $connectionPool ?? Main\Application::getInstance()->getConnectionPool();
	}

	public function read(Item\Document $document): ?Item\B2e\RequiredFieldsCollection
	{
		if ($document->id === null || !$this->supportsGeneration() || !$this->hasSharedGenerationStorage())
		{
			return null;
		}
		try
		{
			$generation = $this->readGeneration($document->id);
			if (!$this->isGeneration($generation))
			{
				return null;
			}
			$entry = $this->cache->get($this->key($document->id));
			if (!is_array($entry) || ($entry['version'] ?? null) !== self::VERSION
				|| ($entry['generation'] ?? null) !== $generation || !is_array($entry['metadata'] ?? null))
			{
				return null;
			}
			$metadata = Item\B2e\RequiredFieldsCollection::createFromJsonArray($entry['metadata']);
			if ($metadata->count() !== count($entry['metadata'])
				|| ($entry['fingerprint'] ?? null) !== $this->fingerprint($document, $metadata)
				|| $this->readGeneration($document->id) !== $generation)
			{
				return null;
			}

			return $metadata;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public function supportsGeneration(): bool
	{
		return $this->connection instanceof Main\DB\MysqlCommonConnection
			|| $this->connection instanceof Main\DB\PgsqlConnection;
	}

	public function beginRefresh(int $documentId): ?string
	{
		if (!$this->supportsGeneration() || !$this->hasSharedGenerationStorage())
		{
			return null;
		}

		return $this->withMaster(function () use ($documentId): ?string {
			$name = $this->lockName($documentId);
			if (!$this->connection->lock($name, 5))
			{
				return null;
			}
			try
			{
				$generation = Main\UuidGenerator::generateV4();
				if (!$this->generationStorage->set($this->generationKey($documentId), $generation, self::TTL)
					|| $this->generationStorage->get($this->generationKey($documentId)) !== $generation)
				{
					return null;
				}

				return $generation;
			}
			catch (\Throwable)
			{
				return null;
			}
			finally
			{
				$this->connection->unlock($name);
			}
		});
	}

	public function invalidate(int $documentId): void
	{
		$this->beginRefresh($documentId);
	}

	public function publish(Item\Document $origin, Item\B2e\RequiredFieldsCollection $metadata, string $generation): void
	{
		if ($origin->id === null || !$this->supportsGeneration() || !$this->hasSharedGenerationStorage()
			|| !$this->isGeneration($generation))
		{
			return;
		}
		$current = $this->documentRepository->getById($origin->id);
		$fingerprint = $this->fingerprint($origin, $metadata);
		if ($current === null || $fingerprint !== $this->fingerprint($current, $metadata))
		{
			return;
		}
		$entry = ['version' => self::VERSION, 'generation' => $generation,
			'fingerprint' => $fingerprint, 'metadata' => $metadata->toArray()];
		$this->withMaster(function () use ($origin, $generation, $entry): void {
			$name = $this->lockName($origin->id);
			if (!$this->connection->lock($name, 5))
			{
				return;
			}
			try
			{
				if ($this->generationStorage->get($this->generationKey($origin->id)) !== $generation)
				{
					return;
				}
				$this->cache->set($this->key($origin->id), $entry, self::TTL);
				if ($this->cache->get($this->key($origin->id)) !== $entry)
				{
					$this->cache->delete($this->key($origin->id));
				}
			}
			finally
			{
				$this->connection->unlock($name);
			}
		});
	}

	private function hasSharedGenerationStorage(): bool
	{
		return $this->generationStorage instanceof Main\Data\Storage\ConnectionBasedPersistentStorage;
	}

	private function readGeneration(int $documentId): mixed
	{
		return $this->withMaster(fn() => $this->generationStorage->get($this->generationKey($documentId)));
	}

	private function withMaster(\Closure $operation): mixed
	{
		$this->connectionPool->useMasterOnly(true);
		try
		{
			return $operation();
		}
		finally
		{
			$this->connectionPool->useMasterOnly(false);
		}
	}

	private function isGeneration(mixed $generation): bool
	{
		return is_string($generation)
			&& preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $generation) === 1;
	}

	private function generationKey(int $documentId): string
	{
		return 'sign.placeholder_registration.v2.' . $documentId;
	}

	private function lockName(int $documentId): string
	{
		return 'sign_placeholder_registration_v2_' . $documentId;
	}

	private function key(int $documentId): string
	{
		return 'required_field_registration_v' . self::VERSION . '_' . $documentId;
	}

	private function fingerprint(Item\Document $document, Item\B2e\RequiredFieldsCollection $metadata): string
	{
		$blank = $document->blankId === null ? null : $this->blankRepository->getById($document->blankId);
		$regionalCodes = $document->blankId === null ? []
			: $this->blockRepository->getExistingB2eRegionalBlockCodesByBlankId($document->blankId);
		sort($regionalCodes);
		$descriptors = [];
		foreach ($metadata as $field)
		{
			$descriptors[] = $this->descriptorResolver->resolve($document, $field,
				$field->role === Role::SIGNER ? BlockParty::LAST_PARTY : BlockParty::NOT_LAST_PARTY);
		}

		return hash('sha256', serialize([
			$document->id, $document->companyEntityId, $document->companyUid, $document->providerCode,
			($this->regionResolver)(), $document->regionDocumentType, $document->langId,
			$document->scenario, $document->scheme, $document->initiatedByType,
			$document->externalIdSourceType, $document->externalDateCreateSourceType,
			$document->hcmLinkCompanyId, $document->hcmLinkDateSettingId,
			$document->hcmLinkExternalIdSettingId, $document->hcmLinkDocumentTypeSettingId,
			$document->blankId, $blank?->hasPlaceholders, $document->representativeId !== null,
			$metadata->toArray(), $regionalCodes, $descriptors,
		]));
	}
}
