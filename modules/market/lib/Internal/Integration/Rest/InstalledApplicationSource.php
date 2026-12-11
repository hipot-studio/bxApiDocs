<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Rest;

use Bitrix\Main\Provider\Params\GridParams;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Rest\Public\Provider\Param\ApplicationListFilter;
use Bitrix\Rest\Public\Provider\Dto\ApplicationListPage;
use Bitrix\Main\Loader;
use Bitrix\Rest\Marketplace\Client;
use Bitrix\Rest\Marketplace\Immune;
use Bitrix\Rest\Public\Provider\ApplicationProvider;
use Bitrix\Rest\Public\Provider\Params\ApplicationFilter;
use Bitrix\Rest\Public\Provider\Params\ApplicationOrigin;

class InstalledApplicationSource
{
	private ?array $immuneCodes = null;

	private ?bool $restAvailable = null;

	private array $availability = [];

	public function __construct(private readonly ?ApplicationProvider $applicationProvider = null)
	{
	}

	public function getImmuneCodes(): array
	{
		if ($this->immuneCodes === null)
		{
			if (!$this->isAvailable('dictionary'))
			{
				return [];
			}
			$this->immuneCodes = $this->readImmuneCodes();
		}

		return $this->immuneCodes;
	}

	public function getCountedCodes(): array
	{
		if (!$this->isAvailable('counted'))
		{
			return [];
		}
		$provider = $this->applicationProvider ?? new ApplicationProvider();

		// Reuse the same Immune snapshot for both grouping and the counted selection.
		return array_values(array_diff(
			$provider->getCodes(new ApplicationFilter(installed: true, origin: ApplicationOrigin::Marketplace)),
			$this->getImmuneCodes(),
		));
	}

	public function getUpdateCodes(): array
	{
		if (!$this->isAvailable('updates'))
		{
			return [];
		}

		return array_keys(Client::getAvailableUpdate());
	}

	public function supportsListRead(): bool
	{
		return $this->isAvailable('list');
	}

	/** @return array{rows: list<array<string, mixed>>, count: int} */
	public function getListPage(
		?bool $active, ?bool $installed, ?array $codes, array $excludedCodes, int $page, int $pageSize,
	): array
	{
		$this->requireListRead();
		$result = ($this->applicationProvider ?? new ApplicationProvider())->getListPage(
			$this->listParams($active, $installed, $codes, $excludedCodes, ($page - 1) * $pageSize, $pageSize),
		);

		return ['rows' => $result->rows, 'count' => $result->count];
	}

	public function getListCount(?bool $active, ?bool $installed, ?array $codes, array $excludedCodes): int
	{
		$this->requireListRead();

		return ($this->applicationProvider ?? new ApplicationProvider())->getListCount(
			$this->listParams($active, $installed, $codes, $excludedCodes, 0, 1),
		);
	}

	private function listParams(
		?bool $active, ?bool $installed, ?array $codes, array $excludedCodes, int $offset, int $limit,
	): GridParams
	{
		return new GridParams(
			new Pager($limit, $offset),
			new ApplicationListFilter(
				active: $active, installed: $installed,
				codes: $codes, excludedCodes: $excludedCodes,
			),
		);
	}

	private function requireListRead(): void
	{
		if (!$this->supportsListRead())
		{
			throw new \LogicException('REST application list read is unavailable.');
		}
	}

	private function isAvailable(string $operation): bool
	{
		return $this->availability[$operation] ??= $this->isRestAvailable() && match ($operation)
		{
			'dictionary' => class_exists(Immune::class) && method_exists(Immune::class, 'getList'),
			'counted' => class_exists(ApplicationProvider::class) && method_exists(ApplicationProvider::class, 'getCodes')
				&& class_exists(ApplicationFilter::class) && class_exists(ApplicationOrigin::class),
			'updates' => class_exists(Client::class) && method_exists(Client::class, 'getAvailableUpdate'),
			'list' => class_exists(ApplicationProvider::class)
				&& method_exists(ApplicationProvider::class, 'getListPage')
				&& method_exists(ApplicationProvider::class, 'getListCount')
				&& class_exists(ApplicationListFilter::class)
				&& class_exists(ApplicationListPage::class),
			default => false,
		};
	}

	protected function isRestAvailable(): bool
	{
		return $this->restAvailable ??= Loader::includeModule('rest');
	}

	protected function readImmuneCodes(): array
	{
		return Immune::getList();
	}
}
