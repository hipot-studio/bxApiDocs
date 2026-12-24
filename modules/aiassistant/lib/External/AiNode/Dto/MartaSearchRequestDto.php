<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\AI\Service\RequestContext\BizprocContext;
use Bitrix\AiAssistant\External\AiNode\Enum\SearchMode;
use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\Main\UuidGenerator;
use InvalidArgumentException;

class MartaSearchRequestDto implements Arrayable
{
	public const DEFAULT_VERSION = '1.0';
	public const DEFAULT_MAX_STEPS = 4;
	public const DEFAULT_MAX_SEARCH_RESULTS = 8;
	public const DEFAULT_MAX_CONTENT_LENGTH = 12000;
	public const MIN_MAX_STEPS = 1;
	public const MAX_MAX_STEPS = 20;
	public const MIN_MAX_SEARCH_RESULTS = 1;
	public const MAX_MAX_SEARCH_RESULTS = 20;
	public const MIN_MAX_CONTENT_LENGTH = 500;
	public const MAX_MAX_CONTENT_LENGTH = 100000;

	public readonly string $uuid;

	public function __construct(
		public readonly int $userId,
		public readonly string $portalUri,
		public readonly string $query,
		public readonly string $portalProductEdition = 'cloud',
		public readonly string $portalRegion = '',
		public readonly ?string $searchProvider = null,
		public readonly ?array $customContext = null,
		public readonly string $version = self::DEFAULT_VERSION,
		public readonly int $maxSteps = self::DEFAULT_MAX_STEPS,
		public readonly int $maxSearchResults = self::DEFAULT_MAX_SEARCH_RESULTS,
		public readonly int $maxContentLength = self::DEFAULT_MAX_CONTENT_LENGTH,
		public readonly array $subjectPayload = [],
		public readonly array $skills = [],
		public readonly SearchMode $mode = SearchMode::Simple,
		public readonly array $userUrls = [],
		public readonly ?BizprocContext $bizprocContext = null,
	)
	{
		if (trim($query) === '')
		{
			throw new InvalidArgumentException('Query cannot be empty');
		}

		$this->validateRange($this->maxSteps, self::MIN_MAX_STEPS, self::MAX_MAX_STEPS, 'maxSteps');
		$this->validateRange(
			$this->maxSearchResults,
			self::MIN_MAX_SEARCH_RESULTS,
			self::MAX_MAX_SEARCH_RESULTS,
			'maxSearchResults',
		);
		$this->validateRange(
			$this->maxContentLength,
			self::MIN_MAX_CONTENT_LENGTH,
			self::MAX_MAX_CONTENT_LENGTH,
			'maxContentLength',
		);

		$this->uuid = UuidGenerator::generateV4();
	}

	public function toArray(): array
	{
		$search = [
			'maxSteps' => $this->maxSteps,
			'maxSearchResults' => $this->maxSearchResults,
			'maxContentLength' => $this->maxContentLength,
		];

		// An absent mode means simple on the receiving side, so the default request stays byte-identical
		// to the one the node sent before this field existed.
		if ($this->mode !== SearchMode::Simple)
		{
			$search['mode'] = $this->mode->value;
		}
		if (in_array($this->mode, [SearchMode::UserPages, SearchMode::DeepWithUserPages], true))
		{
			$search['userUrls'] = $this->userUrls;
		}

		return [
			'version' => $this->version,
			'uuid' => $this->uuid,
			'input' => [
				'query' => $this->query,
				'search' => $search,
			],
			'portal' => [
				'baseUrl' => $this->portalUri,
				'productEdition' => $this->portalProductEdition,
				'region' => $this->portalRegion,
				'SEARCH_PROVIDER' => $this->searchProvider,
			],
		];
	}

	private function validateRange(int $value, int $min, int $max, string $fieldName): void
	{
		if ($value < $min || $value > $max)
		{
			throw new InvalidArgumentException("{$fieldName} must be between {$min} and {$max}");
		}
	}
}
