<?php

namespace Bitrix\Sign\Service\B2e\GoskeyReplacement;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Agent\B2e\GoskeyReplacementStepper;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Debug\Logger;
use Bitrix\Sign\Integration\Bitrix24\B2eTariff;
use Bitrix\Sign\Item\Api\Company\GetResponse;
use Bitrix\Sign\Item\Api\Response;
use Bitrix\Sign\Item\B2e\GoskeyReplacement\Connection;
use Bitrix\Sign\Item\B2e\GoskeyReplacement\ConnectionState;
use Bitrix\Sign\Item\B2e\GoskeyReplacement\PassCursor;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\B2e\CompanyService;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Integration\Crm\MyCompanyService;
use Bitrix\Sign\Type\B2e\GoskeyReplacementStage;
use Bitrix\Sign\Type\ProviderCode;
use Throwable;

/**
 * Preconditions of a replacement pass and the first-phase map of unfit connections.
 */
class PassService
{
	public const NAMED_FAILURE_LIMIT = 20;

	/** A failure without a stage of its own comes from resolving the target of a company. */
	private const DEFAULT_FAILURE_STAGE = 'selection';

	public function __construct(
		private readonly DocumentRepository $documentRepository,
		private readonly CompanyService $companyService,
		private readonly TargetResolver $targetResolver,
		private readonly CompanyReplacementService $companyReplacementService,
		private readonly MyCompanyService $myCompanyService,
	)
	{
	}

	public function isEnabled(): bool
	{
		return Feature::instance()->isGoskeyAutoReplacementEnabled()
			&& !$this->myCompanyService->isTaxIdIsCompanyId()
		;
	}

	public function hasCandidates(): bool
	{
		return $this->documentRepository->hasTemplateCarriersOnGoskey();
	}

	public function launch(): void
	{
		if (!$this->isEnabled() || !$this->hasCandidates())
		{
			return;
		}

		GoskeyReplacementStepper::bind(60);
	}

	public function processNextPage(PassCursor $cursor): ?PassCursor
	{
		if ($cursor->openCompanyId === 0)
		{
			$companyId = $this->documentRepository->findNextTemplateCarrierCompanyId($cursor->lastCompanyId);
			if ($companyId === null)
			{
				return null;
			}

			try
			{
				$resolved = $this->resolveReplacementMap($companyId);
				$map = $resolved['map'];
				if ($map === null)
				{
					$this->logNamedFailures(
						[$resolved['silenceReason'] ?? ('safe is silent for company ' . $companyId)],
						$cursor->failed,
					);

					return $cursor->withCounters(0, 1)->closeCompany($companyId);
				}

				$this->logSelection($companyId, $resolved['usedConnectionCount'], count($map));
				if ($map === [])
				{
					return $cursor->closeCompany($companyId);
				}

				$cursor = $cursor->openCompany($companyId, $map);
			}
			catch (Throwable $exception)
			{
				$this->logNamedFailures([$exception], $cursor->failed);

				return $cursor->withCounters(0, 1)->closeCompany($companyId);
			}
		}

		try
		{
			$page = $this->companyReplacementService->processPage(
				$cursor->openCompanyId,
				$cursor->lastDocumentId,
				$cursor->replacements,
			);
		}
		catch (Throwable $exception)
		{
			// A page that throws must not end the pass: the step would finish, its saved cursor
			// would be dropped, and the companies behind this one would never be reached.
			$this->logNamedFailures([$exception], $cursor->failed, GoskeyReplacementStage::Replacement->value);

			return $cursor->withCounters(0, 1)->closeCompany($cursor->openCompanyId);
		}

		$data = $page->getData();
		$failures = is_array($data['failures'] ?? null) ? $data['failures'] : [];
		$replaced = (int)($data['replacedCount'] ?? 0);
		$fetched = (int)($data['fetchedCount'] ?? 0);
		$lastDocumentId = (int)($data['lastId'] ?? $cursor->lastDocumentId);

		$this->logNamedFailures($failures, $cursor->failed, GoskeyReplacementStage::Replacement->value);
		$cursor = $cursor->withCounters($replaced, count($failures));
		if ($fetched < CompanyReplacementService::PAGE_SIZE)
		{
			return $cursor->closeCompany($cursor->openCompanyId);
		}

		return $cursor->withDocumentId($lastDocumentId);
	}

	/**
	 * @return array<string, array{uid: string, code: string}>|null
	 */
	public function buildReplacementMap(int $companyId): ?array
	{
		return $this->resolveReplacementMap($companyId)['map'];
	}

	/**
	 * @return array{
	 *     map: array<string, array{uid: string, code: string}>|null,
	 *     silenceReason: string|null,
	 *     usedConnectionCount: int
	 * }
	 */
	private function resolveReplacementMap(int $companyId): array
	{
		$companyUids = $this->documentRepository->listTemplateCarrierCompanyUids($companyId);
		if ($companyUids === [])
		{
			return [
				'map' => [],
				'silenceReason' => null,
				'usedConnectionCount' => 0,
			];
		}

		$usedConnectionCount = count($companyUids);
		$statesResponse = $this->companyService->listProviderStates($companyUids);
		if (!$statesResponse->isSuccess())
		{
			return [
				'map' => null,
				'silenceReason' => $this->describeSafeSilence($companyId, $statesResponse),
				'usedConnectionCount' => $usedConnectionCount,
			];
		}

		$unfitGroups = $this->collectUnfitGroups($statesResponse->results);
		if ($unfitGroups === [])
		{
			return [
				'map' => [],
				'silenceReason' => null,
				'usedConnectionCount' => $usedConnectionCount,
			];
		}

		$companiesResponse = $this->companyService->getCompanies(
			array_column($unfitGroups, 'taxId'),
			ProviderCode::getAllFormattedCodes(),
		);
		if (!$companiesResponse->isSuccess())
		{
			return [
				'map' => null,
				'silenceReason' => $this->describeSafeSilence($companyId, $companiesResponse),
				'usedConnectionCount' => $usedConnectionCount,
			];
		}

		return [
			'map' => $this->assembleMap($unfitGroups, $companiesResponse),
			'silenceReason' => null,
			'usedConnectionCount' => $usedConnectionCount,
		];
	}

	/**
	 * The count is of the connections the template carriers of this company sit on, not of the
	 * connections the company has: a company registered with five providers whose templates use
	 * two of them is two here.
	 */
	private function logSelection(int $companyId, int $usedConnections, int $replacementCount): void
	{
		$this->getLogger()->debug(
			'[{stage}] Goskey replacement: company {companyId} scanned,'
			. ' connections in use {usedConnections}, replacements {replacementCount}',
			[
				'stage' => GoskeyReplacementStage::Selection->value,
				'companyId' => $companyId,
				'usedConnections' => $usedConnections,
				'replacementCount' => $replacementCount,
			],
		);
	}

	/**
	 * Writes named failure records while the pass budget still allows it. The stage tells which
	 * link of the pass refused: resolving the target of a company, or writing a carrier of a page.
	 *
	 * @param list<string|\Throwable> $failures
	 * @return int how many of the given items were written
	 */
	public function logNamedFailures(
		array $failures,
		int $alreadyFailed,
		string $stage = self::DEFAULT_FAILURE_STAGE,
	): int
	{
		$budget = max(0, self::NAMED_FAILURE_LIMIT - $alreadyFailed);
		if ($budget === 0 || $failures === [])
		{
			return 0;
		}

		$named = array_slice($failures, 0, $budget);
		$logger = $this->getLogger();
		foreach ($named as $failure)
		{
			$logger->error('[{stage}] Goskey replacement failed: {reason}', [
				'stage' => $stage,
				'reason' => $this->stringifyFailure($failure),
			]);
		}

		return count($named);
	}

	public function logPassSummary(int $companies, int $replaced, int $failed): void
	{
		$this->getLogger()->info(
			'[{stage}] Goskey replacement pass finished: companies {companies},'
			. ' replaced {replaced}, failed {failed}',
			[
				'stage' => GoskeyReplacementStage::Agent->value,
				'companies' => $companies,
				'replaced' => $replaced,
				'failed' => $failed,
			],
		);
	}

	private function describeSafeSilence(int $companyId, Response $response): string
	{
		$codes = [];
		foreach ($response->getErrors() as $error)
		{
			$code = $error->getCode();
			if ($code !== 0 && $code !== '0' && $code !== '')
			{
				$codes[] = (string)$code;
			}
		}

		$detail = $codes !== []
			? implode(', ', $codes)
			: implode('; ', $response->getErrorMessages())
		;
		if ($detail === '')
		{
			return 'safe is silent for company ' . $companyId;
		}

		return 'safe is silent for company ' . $companyId . ': ' . $detail;
	}

	private function stringifyFailure(string|Throwable $failure): string
	{
		if ($failure instanceof Throwable)
		{
			return $failure->getMessage();
		}

		return $failure;
	}

	private function getLogger(): Logger
	{
		return Container::instance()->getLogger('Agent');
	}

	/**
	 * @param list<mixed> $results
	 * @return list<array{taxId: string, uids: list<string>}>
	 */
	private function collectUnfitGroups(array $results): array
	{
		$uidsByTaxId = [];
		$taxIdOrder = [];
		foreach ($this->parseConnectionStates($results) as $state)
		{
			if ($this->targetResolver->classify($state) !== TargetResolver::UNFIT)
			{
				continue;
			}

			if ($state->taxId === null || $state->taxId === '')
			{
				continue;
			}

			$key = $this->taxIdKey($state->taxId);
			if (!isset($uidsByTaxId[$key]))
			{
				$taxIdOrder[$key] = $state->taxId;
				$uidsByTaxId[$key] = [];
			}

			$uidsByTaxId[$key][] = $state->uid;
		}

		$groups = [];
		foreach ($taxIdOrder as $key => $taxId)
		{
			$groups[] = [
				'taxId' => $taxId,
				'uids' => $uidsByTaxId[$key],
			];
		}

		return $groups;
	}

	/**
	 * @param list<array{taxId: string, uids: list<string>}> $unfitGroups
	 * @return array<string, array{uid: string, code: string}>
	 */
	private function assembleMap(array $unfitGroups, GetResponse $companiesResponse): array
	{
		$isGoskeyLiteRestricted = B2eTariff::instance()->isGoskeyLiteRestrictedInCurrentTariff();
		$companiesByTaxId = $this->parseCompaniesByTaxId($companiesResponse->companies);
		$map = [];
		foreach ($unfitGroups as $group)
		{
			$company = $companiesByTaxId[$this->taxIdKey($group['taxId'])] ?? null;
			if ($company === null)
			{
				continue;
			}

			$target = $this->targetResolver->resolveTarget(
				$company['connections'],
				$company['goskeyLiteAvailable'],
				$isGoskeyLiteRestricted,
			);
			if ($target === null)
			{
				continue;
			}

			foreach ($group['uids'] as $uid)
			{
				$map[$uid] = [
					'uid' => $target->uid,
					'code' => $target->code,
				];
			}
		}

		return $map;
	}

	/**
	 * @param list<mixed> $results
	 * @return list<ConnectionState>
	 */
	private function parseConnectionStates(array $results): array
	{
		$states = [];
		foreach ($results as $row)
		{
			if (!is_array($row))
			{
				continue;
			}

			$uid = $row['uid'] ?? null;
			if (!is_string($uid) || $uid === '')
			{
				continue;
			}

			$states[] = new ConnectionState(
				uid: $uid,
				exists: (bool)($row['exists'] ?? false),
				deleted: (bool)($row['deleted'] ?? false),
				expires: $this->intOrNull($row['expires'] ?? null),
				taxId: $this->stringOrNull($row['taxId'] ?? null),
			);
		}

		return $states;
	}

	/**
	 * @param list<mixed> $companies
	 * @return array<string, array{connections: list<Connection>, goskeyLiteAvailable: bool}>
	 */
	private function parseCompaniesByTaxId(array $companies): array
	{
		$byTaxId = [];
		foreach ($companies as $company)
		{
			if (!is_array($company))
			{
				continue;
			}

			$taxId = $this->stringOrNull($company['taxId'] ?? null);
			if ($taxId === null)
			{
				continue;
			}

			$byTaxId[$this->taxIdKey($taxId)] = [
				'connections' => $this->parseConnections($company['providers'] ?? []),
				'goskeyLiteAvailable' => (bool)($company['goskey_lite_available'] ?? false),
			];
		}

		return $byTaxId;
	}

	private function taxIdKey(string $taxId): string
	{
		return 'tax:' . $taxId;
	}

	/**
	 * @param mixed $providers
	 * @return list<Connection>
	 */
	private function parseConnections(mixed $providers): array
	{
		if (!is_array($providers))
		{
			return [];
		}

		$connections = [];
		foreach ($providers as $provider)
		{
			if (!is_array($provider) || ($provider['virtual'] ?? false) === true)
			{
				continue;
			}

			$uid = $provider['uid'] ?? null;
			if (!is_string($uid) || $uid === '')
			{
				continue;
			}

			$code = $this->normalizeProviderCode($provider['code'] ?? null);
			if ($code === null)
			{
				continue;
			}

			$connections[] = new Connection(
				uid: $uid,
				code: $code,
				dateCreate: $this->dateTimeFromTimestamp($provider['date'] ?? null),
				expires: $this->dateTimeFromTimestamp($provider['expires'] ?? null),
			);
		}

		return $connections;
	}

	/**
	 * @return ProviderCode::*|null
	 */
	private function normalizeProviderCode(mixed $code): ?string
	{
		if ($code instanceof \BackedEnum)
		{
			$code = $code->value;
		}

		if (!is_string($code) || $code === '')
		{
			return null;
		}

		return ProviderCode::createFromProviderLikeString($code);
	}

	private function dateTimeFromTimestamp(mixed $value): ?DateTime
	{
		if (!is_numeric($value))
		{
			return null;
		}

		return DateTime::createFromTimestamp((int)$value);
	}

	private function intOrNull(mixed $value): ?int
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		if (!is_numeric($value))
		{
			return null;
		}

		return (int)$value;
	}

	private function stringOrNull(mixed $value): ?string
	{
		if (is_int($value) || is_float($value))
		{
			return (string)$value;
		}

		if (!is_string($value) || $value === '')
		{
			return null;
		}

		return $value;
	}
}
