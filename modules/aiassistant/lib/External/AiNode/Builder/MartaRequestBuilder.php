<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Builder;

use Bitrix\AI\Service\RequestContext\BizprocContext;
use Bitrix\AiAssistant\Core\Dto\MartaMcpServerDto;
use Bitrix\AiAssistant\Core\Helper\Uuid;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaNodeDto;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaFilePolicyDto;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaInputFileDto;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaRequestDto;
use Bitrix\Main\Engine\UrlManager;
use RuntimeException;

/**
 * Builder for constructing MartaRequestDto
 */
class MartaRequestBuilder
{
	private ?BizprocContext $bizprocContext = null;
	private ?int $userId = null;
	private ?string $query = null;
	private ?MartaNodeDto $node = null;
	private array $mcpServers = [];
	private ?array $customContext = null;
	private array $knowledgeBaseIds = [];
	private array $tools = [];
	private array $mcpExternalAuthIds = [];
	private array $subjectPayload = [];
	private string $version = '1';
	private ?string $searchMode = null;
	private array $skillDomains = [];
	private int|float|null $deadlineAt = null;
	/** @var list<MartaInputFileDto> */
	private array $files = [];
	private ?MartaFilePolicyDto $filePolicy = null;
	private ?array $fileOutput = null;
	private ?string $requestId = null;

	public function setBizprocContext(?BizprocContext $bizprocContext): self
	{
		$this->bizprocContext = $bizprocContext;

		return $this;
	}

	public function setRequestId(string $requestId): self
	{
		$this->requestId = $requestId;

		return $this;
	}

	/**
	 * @param list<MartaInputFileDto> $files
	 */
	public function setFiles(array $files, MartaFilePolicyDto $filePolicy): self
	{
		foreach ($files as $file)
		{
			if (!$file instanceof MartaInputFileDto)
			{
				throw new RuntimeException('All files must be instances of MartaInputFileDto.');
			}
		}

		$this->files = array_values($files);
		$this->filePolicy = $filePolicy;

		return $this;
	}

	public function setDeadlineAt(int|float|null $deadlineAt): self
	{
		$this->deadlineAt = $deadlineAt;

		return $this;
	}

	public function setFileOutput(array $fileOutput): self
	{
		$this->fileOutput = $fileOutput;

		return $this;
	}

	/**
	 * Engine version routing ('1' | '2').
	 */
	public function setVersion(string $version): self
	{
		$this->version = $version;

		return $this;
	}

	/**
	 * Web-search mode (off|auto|force).
	 */
	public function setSearchMode(?string $searchMode): self
	{
		$this->searchMode = $searchMode;

		return $this;
	}

	/**
	 * Selected skill domain ids (from Marta capabilities catalog).
	 *
	 * @param string[] $domains
	 */
	public function setSkillDomains(array $domains): self
	{
		$this->skillDomains = array_values(array_filter(array_map('strval', $domains)));

		return $this;
	}

	/**
	 * Set the user ID (REQUIRED before calling build())
	 */
	public function setUserId(int $userId): self
	{
		$this->userId = $userId;

		return $this;
	}

	/**
	 * Set the query text (REQUIRED before calling build())
	 */
	public function setQuery(string $query): self
	{
		$this->query = $query;

		return $this;
	}

	/**
	 * Set the node configuration (REQUIRED before calling build())
	 */
	public function setNode(MartaNodeDto $node): self
	{
		$this->node = $node;

		return $this;
	}

	/**
	 * Set MCP servers from an array of DTOs (replaces existing servers)
	 *
	 * @param MartaMcpServerDto[] $servers Array of MCP server DTOs
	 * @return self
	 */
	public function setMcpServers(array $servers): self
	{
		$this->mcpServers = [];
		foreach ($servers as $server)
		{
			if (!$server instanceof MartaMcpServerDto)
			{
				throw new RuntimeException(
					'All servers must be instances of MartaMcpServerDto. Use MartaMcpServerDto objects for type safety.',
				);
			}
			$this->mcpServers[] = $server;
		}

		return $this;
	}

	public function addMcpServer(MartaMcpServerDto $server): self
	{
		$this->mcpServers[] = $server;

		return $this;
	}

	public function setCustomContext(array $customContext): self
	{
		$this->customContext = $customContext;

		return $this;
	}

	/**
	 * @param string[] $ids
	 * @return $this
	 */
	public function setKnowledgeBaseIds(array $ids): self
	{
		$this->knowledgeBaseIds = [];
		foreach ($ids as $id)
		{
			$this->validateKnowledgeBaseId($id);
			$this->knowledgeBaseIds[] = $id;
		}

		return $this;
	}

	public function addKnowledgeBaseId(string $id): self
	{
		$this->validateKnowledgeBaseId($id);
		$this->knowledgeBaseIds[] = $id;

		return $this;
	}

	private function validateKnowledgeBaseId(string $id): void
	{
		if (!Uuid::isValidV4Uuid($id))
		{
			throw new RuntimeException('Knowledge base IDs must be valid UUID v4 strings.');
		}
	}

	/**
	 * @param string[] $tools
	 * @return $this
	 */
	public function setTools(array $tools): self
	{
		$this->tools = $tools;

		return $this;
	}

	public function addTool(string $tool): self
	{
		$this->tools[] = $tool;

		return $this;
	}

	/**
	 * @param int[] $ids
	 * @return $this
	 */
	public function setMcpExternalAuthIds(array $ids): self
	{
		$this->mcpExternalAuthIds = $ids;

		return $this;
	}

	public function addMcpExternalAuthId(int $id): self
	{
		$this->mcpExternalAuthIds[] = $id;

		return $this;
	}

	public function setSubjectPayload(array $payload): self
	{
		$this->subjectPayload = $payload;

		return $this;
	}

	public function build(): MartaRequestDto
	{
		if ($this->userId === null)
		{
			throw new RuntimeException(
				'User ID is required. Use setUserId() to set it.',
			);
		}

		if ($this->query === null)
		{
			throw new RuntimeException(
				'Query is required. Use setQuery() to set it.',
			);
		}

		if ($this->node === null)
		{
			throw new RuntimeException(
				'Node configuration is required. Use setNode() to set it.',
			);
		}

		$mcpServers = [];
		foreach ($this->mcpServers as $server)
		{
			$mcpServers[] = $server->toArray();
		}

		$portalUri = UrlManager::getInstance()->getHostUrl();

		return new MartaRequestDto(
			userId: $this->userId,
			portalUri: $portalUri,
			query: $this->query,
			node: $this->node,
			mcpServers: !empty($mcpServers) ? $mcpServers : null,
			customContext: $this->customContext,
			version: $this->version,
			knowledgeBaseIds: !empty($this->knowledgeBaseIds) ? $this->knowledgeBaseIds : [],
			tools: $this->tools,
			mcpExternalAuthIds: $this->mcpExternalAuthIds,
			subjectPayload: $this->subjectPayload,
			searchMode: $this->searchMode,
			skillDomains: $this->skillDomains,
			deadlineAt: $this->deadlineAt,
			files: $this->files,
			filePolicy: $this->filePolicy,
			fileOutput: $this->fileOutput,
			requestId: $this->requestId,
			bizprocContext: $this->bizprocContext,
		);
	}
}
