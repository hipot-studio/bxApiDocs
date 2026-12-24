<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Builder;

use Bitrix\AI\Service\RequestContext\BizprocContext;
use Bitrix\AiAssistant\DataProviders\PortalProvider;
use Bitrix\AiAssistant\External\AiNode\Dto\MartaSearchRequestDto;
use Bitrix\AiAssistant\External\AiNode\Enum\SearchMode;
use RuntimeException;

class MartaSearchRequestBuilder
{
	private ?BizprocContext $bizprocContext = null;
	private ?int $userId = null;
	private ?string $query = null;
	private ?string $portalUri = null;
	private ?array $customContext = null;
	private int $maxSteps = MartaSearchRequestDto::DEFAULT_MAX_STEPS;
	private int $maxSearchResults = MartaSearchRequestDto::DEFAULT_MAX_SEARCH_RESULTS;
	private int $maxContentLength = MartaSearchRequestDto::DEFAULT_MAX_CONTENT_LENGTH;
	private SearchMode $mode = SearchMode::Simple;
	private array $userUrls = [];
	private array $subjectPayload = [];
	private ?array $skills = null;

	public function setBizprocContext(?BizprocContext $bizprocContext): self
	{
		$this->bizprocContext = $bizprocContext;

		return $this;
	}

	public function setUserId(int $userId): self
	{
		$this->userId = $userId;

		return $this;
	}

	public function setQuery(string $query): self
	{
		$this->query = $query;

		return $this;
	}

	public function setPortalUri(string $portalUri): self
	{
		$this->portalUri = $portalUri;

		return $this;
	}

	public function setCustomContext(array $customContext): self
	{
		$this->customContext = $customContext;

		return $this;
	}

	public function setSearchOptions(array $options): self
	{
		$this->maxSteps = (int)($options['maxSteps'] ?? $this->maxSteps);
		$this->maxSearchResults = (int)($options['maxSearchResults'] ?? $this->maxSearchResults);
		$this->maxContentLength = (int)($options['maxContentLength'] ?? $this->maxContentLength);
		$mode = $options['mode'] ?? null;
		$this->mode = $mode instanceof SearchMode ? $mode : $this->mode;
		$this->userUrls = is_array($options['userUrls'] ?? null) ? $options['userUrls'] : [];

		return $this;
	}

	public function setSubjectPayload(array $payload): self
	{
		$this->subjectPayload = $payload;

		return $this;
	}

	public function setSkills(array $skills): self
	{
		$this->skills = $skills;

		return $this;
	}

	public function build(): MartaSearchRequestDto
	{
		if ($this->userId === null)
		{
			throw new RuntimeException('User ID is required. Use setUserId() to set it.');
		}

		if ($this->query === null)
		{
			throw new RuntimeException('Query is required. Use setQuery() to set it.');
		}

		if ($this->portalUri === null)
		{
			throw new RuntimeException('Portal URI is required. Use setPortalUri() to set it.');
		}

		if ($this->skills === null)
		{
			throw new RuntimeException('Skills are required. Use setSkills() to set them.');
		}

		$portalData = $this->getPortalData();

		return new MartaSearchRequestDto(
			userId: $this->userId,
			portalUri: $this->portalUri,
			query: $this->query,
			portalProductEdition: (string)($portalData['PORTAL_PRODUCT_EDITION'] ?? 'cloud'),
			portalRegion: (string)($portalData['PORTAL_REGION'] ?? ''),
			searchProvider: isset($portalData['SEARCH_PROVIDER']) ? (string)$portalData['SEARCH_PROVIDER'] : null,
			customContext: $this->customContext,
			maxSteps: $this->maxSteps,
			maxSearchResults: $this->maxSearchResults,
			maxContentLength: $this->maxContentLength,
			subjectPayload: $this->subjectPayload,
			skills: $this->skills,
			mode: $this->mode,
			userUrls: $this->userUrls,
			bizprocContext: $this->bizprocContext,
		);
	}

	// Seam: the portal answer is stand state, so tests substitute it instead of reading the portal.
	protected function getPortalData(): array
	{
		return (new PortalProvider())->getData(
			$this->userId ?? 0,
			'',
			['PORTAL_PRODUCT_EDITION', 'PORTAL_REGION', 'SEARCH_PROVIDER'],
		);
	}
}
