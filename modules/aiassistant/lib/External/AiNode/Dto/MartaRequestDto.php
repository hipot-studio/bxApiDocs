<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\AI\Service\RequestContext\BizprocContext;
use Bitrix\AiAssistant\DataProviders\PortalProvider;
use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\Main\UuidGenerator;
use InvalidArgumentException;

/**
 * DTO for building Marta AI request
 * Note: Context is generated internally by MartaAiClient and cannot be passed from outside
 */
class MartaRequestDto implements Arrayable
{
	public readonly string $uuid;

	public function __construct(
		public readonly int $userId,
		public readonly string $portalUri,
		public readonly string $query,
		public readonly MartaNodeDto $node,
		public readonly ?array $mcpServers = null,
		public readonly ?array $customContext = null,
		public readonly string $version = '1',
		public readonly array $knowledgeBaseIds = [],
		public readonly array $tools = [],
		public readonly array $mcpExternalAuthIds = [],
		public readonly array $subjectPayload = [],
		// Web-search mode (off|auto|force) injected into context by MartaAiClient;
		// selected skill domains serialized as featureFlags.skills below.
		public readonly ?string $searchMode = null,
		public readonly array $skillDomains = [],
		public readonly int|float|null $deadlineAt = null,
		/** @var list<MartaInputFileDto> */
		public readonly array $files = [],
		public readonly ?MartaFilePolicyDto $filePolicy = null,
		public readonly ?array $fileOutput = null,
		?string $requestId = null,
		public readonly ?BizprocContext $bizprocContext = null,
	)
	{
		if (trim($query) === '')
		{
			throw new InvalidArgumentException('Query cannot be empty');
		}
		$this->uuid = $requestId ?? UuidGenerator::generateV4();
		if (trim($this->uuid) === '')
		{
			throw new InvalidArgumentException('Request ID cannot be empty.');
		}
		if ($deadlineAt !== null && (!is_finite((float)$deadlineAt) || $deadlineAt <= 0 || $deadlineAt > 9007199254740991))
		{
			throw new InvalidArgumentException('Invalid execution deadline.');
		}
		if ($files !== [] && ($version !== '2' || $filePolicy === null || $deadlineAt === null))
		{
			throw new InvalidArgumentException('Input files require Marta node v2, file policy and deadline.');
		}
		if ($files === [] && $filePolicy !== null)
		{
			throw new InvalidArgumentException('File policy requires input files.');
		}
		if ($fileOutput !== null)
		{
			$this->validateFileOutput($fileOutput);
			if ($version !== '2' || $deadlineAt === null)
			{
				throw new InvalidArgumentException('File output requires Marta node v2 and deadline.');
			}
		}
		foreach ($files as $file)
		{
			if (!$file instanceof MartaInputFileDto)
			{
				throw new InvalidArgumentException('Invalid input file descriptor type.');
			}
		}
	}

	public function toArray(): array
	{
		$result = [
			'version' => $this->version,
			'uuid' => $this->uuid,
			'node' => $this->node->toArray(),
			'input' => [
				'query' => $this->query,
			],
		];
		if ($this->files !== [])
		{
			$result['input']['files'] = array_map(
				static fn(MartaInputFileDto $file): array => $file->toArray(),
				$this->files,
			);
			$result['input']['filePolicy'] = $this->filePolicy->toArray();
		}

		$result['mcp'] = [
			'servers' => $this->mcpServers ?? [],
		];
		if ($this->deadlineAt !== null)
		{
			$result['deadlineAt'] = $this->deadlineAt;
		}
		if ($this->fileOutput !== null)
		{
			$result['fileOutput'] = $this->fileOutput;
		}

		// Selected skill domains → featureFlags.skills (fail-closed on Marta side).
		// Presence of a key means "enabled"; value is an (currently empty) per-skill config.
		if (!empty($this->skillDomains))
		{
			$skills = [];
			foreach ($this->skillDomains as $domainId)
			{
				$skills[(string)$domainId] = new \stdClass();
			}
			$result['featureFlags'] = ['skills' => $skills];
		}

		$portalProvider = new PortalProvider();
		$portalData = $portalProvider->getData(
			$this->userId,
			'',
			['PORTAL_PRODUCT_EDITION', 'PORTAL_REGION'],
		);

		$result['portal'] = [
			'baseUrl' => $this->portalUri,
			'productEdition' => $portalData['PORTAL_PRODUCT_EDITION'] ?? 'cloud',
			'region' => $portalData['PORTAL_REGION'] ?? '',
		];

		return $result;
	}

	private function validateFileOutput(array $fileOutput): void
	{
		$runId = $fileOutput['runId'] ?? null;
		if (
			($fileOutput['version'] ?? null) !== 1
			|| !is_string($runId)
			|| $runId !== $this->uuid
			|| !is_string($fileOutput['token'] ?? null)
			|| trim($fileOutput['token']) === ''
		)
		{
			throw new InvalidArgumentException('Invalid file output capability.');
		}
		foreach (['prepareUrl', 'uploadUrl', 'statusUrl'] as $urlField)
		{
			if (!is_string($fileOutput[$urlField] ?? null) || trim($fileOutput[$urlField]) === '')
			{
				throw new InvalidArgumentException('Invalid file output capability URL.');
			}
		}
	}
}
