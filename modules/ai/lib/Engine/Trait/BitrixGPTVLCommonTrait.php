<?php declare(strict_types=1);

namespace Bitrix\AI\Engine\Trait;

use Bitrix\AI\Config;
use Bitrix\AI\Context\Message;
use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AI\Image\Compression\Base64ImageBudget;
use Bitrix\AI\Image\Compression\CompressionResult;
use Bitrix\AI\Image\Compression\JpegProfileCompressor;
use Bitrix\AI\Image\ImageReference;
use Bitrix\AI\Logger\LoggerService;
use Bitrix\AI\Payload\Text;
use Bitrix\AI\Quality;
use Bitrix\AI\Result;
use Bitrix\AI\Tokenizer\GPT;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;

trait BitrixGPTVLCommonTrait
{
	/** @var array{history: array<int, ImageReference[]>, current: ImageReference[]}|null */
	private ?array $preparedImages = null;

	/**
	 * Recodes every base64 picture of the history and of the current message by the jpeg-v1 profile
	 * and fits them into the base64 budget; the result is what the request body is built from.
	 *
	 * @return bool False when the pictures of the current message alone do not fit the budget.
	 */
	public function prepareImages(): bool
	{
		$this->preparedImages = null;
		$compressor = new JpegProfileCompressor();
		$notes = [];

		$history = [];
		if ($this->params['collect_context'] ?? false)
		{
			foreach ($this->getMessages() as $index => $message)
			{
				$history[$index] = $this->compressBase64Images(
					$compressor,
					$this->resolveImagesFromMeta($message->getMeta('images')),
					'history' . $index,
					$notes,
				);
			}
		}
		$current = $this->compressBase64Images($compressor, $this->images, 'current', $notes);

		$budget = new Base64ImageBudget();
		$limit = $budget->getLimit();
		$fitted = $budget->fit($history, $current, $limit);
		$summary = 'profile=' . JpegProfileCompressor::PROFILE . " limit={$limit}";

		if ($fitted === null)
		{
			$this->logImages(
				$summary
				. ' rejected: current base64 ' . Base64ImageBudget::countBytes($current) . ' exceeds the limit;'
				. ' images: ' . implode('; ', $notes)
			);

			return false;
		}

		if ($notes !== [])
		{
			$sent = Base64ImageBudget::countBytes($fitted['current']);
			foreach ($fitted['history'] as $images)
			{
				$sent += Base64ImageBudget::countBytes($images);
			}

			$this->logImages(
				"{$summary} base64={$sent} dropped={$fitted['dropped']} droppedBytes={$fitted['droppedBytes']};"
				. ' images: ' . implode('; ', $notes)
			);
		}

		$this->preparedImages = [
			'history' => $fitted['history'],
			'current' => $fitted['current'],
		];

		return true;
	}

	/**
	 * @param JpegProfileCompressor $compressor
	 * @param ImageReference[] $images
	 * @param string $label Position of the images in the request, for the log.
	 * @param string[] $notes Log notes, one per base64 picture.
	 * @return ImageReference[]
	 */
	private function compressBase64Images(
		JpegProfileCompressor $compressor,
		array $images,
		string $label,
		array &$notes,
	): array
	{
		$result = [];
		foreach (array_values($images) as $position => $image)
		{
			$data = $image->getBase64Data();
			if ($data === null)
			{
				$result[] = $image;

				continue;
			}

			$bytes = base64_decode($data, true);
			$compression = $bytes === false
				? CompressionResult::createFallback(CompressionResult::REASON_DECODE_ERROR, 0, 0)
				: $compressor->compress($bytes)
			;
			$prepared = $compression->isCopy()
				? ImageReference::fromBase64(base64_encode((string)$compression->jpeg), 'image/jpeg')
				: $image
			;
			$notes[] = "{$label}.{$position} " . $this->describeCompression(
				$compression,
				$bytes,
				strlen($data),
				strlen((string)$prepared->getBase64Data()),
			);
			$result[] = $prepared;
		}

		return $result;
	}

	/**
	 * Sizes in bytes and sides before and after, the step and the fallback reason - never the picture itself.
	 */
	private function describeCompression(
		CompressionResult $compression,
		string|false $bytes,
		int $base64Before,
		int $base64After,
	): string
	{
		$size = $bytes === false ? false : @getimagesizefromstring($bytes);
		$before = $compression->inputBytes . 'b' . (is_array($size) ? " {$size[0]}x{$size[1]}" : '');

		if ($compression->isCopy())
		{
			return
				"copy {$before} -> {$compression->outputBytes}b {$compression->width}x{$compression->height}"
				. " q{$compression->quality} base64 {$base64Before}->{$base64After} {$compression->durationMs}ms"
			;
		}

		return
			"fallback {$before} reason={$compression->reason} base64 {$base64Before} {$compression->durationMs}ms"
		;
	}

	private function logImages(string $message): void
	{
		try
		{
			ServiceLocator::getInstance()->get(LoggerService::class)->logMessage('VL_IMAGES', $message);
		}
		catch (\Throwable)
		{
			// The log is diagnostics only: without HTTP_HOST (CLI, agents) LoggerService cannot even be built
		}
	}

	/**
	 * @return array{history: array<int, ImageReference[]>, current: ImageReference[]}
	 * @throws SystemException When the pictures of the current message do not fit the base64 budget.
	 */
	private function getPreparedImages(): array
	{
		if ($this->preparedImages === null && !$this->prepareImages())
		{
			throw new SystemException('Images of the current message exceed the base64 budget');
		}

		return $this->preparedImages;
	}

	protected function getSystemParameters(): array
	{
		return [
			'model' => $this->getModel(),
			'temperature' => self::TEMPERATURE,
			'max_tokens' => self::MAX_TOKENS,
		];
	}

	public function setResponseJsonMode(bool $enable): void
	{
		$this->isModeResponseJson = $enable;
	}

	protected function getMessageLength(Message $message): int
	{
		$content = $message->getContent();

		return $this->getTokenizer()->count($content);
	}

	/**
	 * Builds multimodal content array from text and ImageReference objects.
	 *
	 * @param string $text Text content.
	 * @param ImageReference[] $images
	 * @return string|array Plain string if no images, multimodal array otherwise.
	 */
	private function buildMultimodalContent(string $text, array $images = []): string|array
	{
		if (empty($images))
		{
			return $text;
		}

		$userId = $this->getContext()->getUserId();

		$content = [];
		$content[] = ['type' => 'text', 'text' => $text];

		foreach ($images as $image)
		{
			$content[] = [
				'type' => 'image_url',
				'image_url' => [
					'url' => $image->toApiUrl($userId),
				],
			];
		}

		return $content;
	}

	/**
	 * Resolves raw image arrays from context message meta into ImageReference objects.
	 *
	 * @param array|null $rawImages Raw arrays from $message->getMeta('images').
	 * @return ImageReference[]
	 */
	private function resolveImagesFromMeta(?array $rawImages): array
	{
		if (empty($rawImages))
		{
			return [];
		}

		$resolved = [];
		foreach ($rawImages as $raw)
		{
			$ref = ImageReference::fromArray($raw);
			if ($ref !== null)
			{
				$resolved[] = $ref;
			}
		}

		return $resolved;
	}

	private function getPreparedMessages(): array
	{
		$images = $this->getPreparedImages();
		$data = [];

		// system role (instruction) — always plain text
		if ($role = $this->payload->getRole())
		{
			$data[] = [
				'role' => self::SYSTEM_ROLE,
				'content' => $role->getInstruction(),
			];
		}

		// context messages (multi-turn history)
		if ($this->params['collect_context'] ?? false)
		{
			foreach ($this->getMessages() as $index => $message)
			{
				$content = $this->buildMultimodalContent(
					$message->getContent(),
					$images['history'][$index] ?? []
				);

				$data[] = [
					'role' => $message->getRole(self::DEFAULT_ROLE),
					'content' => $content,
				];
			}
			unset($this->params['collect_context']);
		}

		if ($this->payload::class === Text::class)
		{
			$this->payload->setPayload(str_replace(['/think', '/no_think'], '', $this->payload->getData()));
		}

		// current user message (payload + images from engine)
		$content = $this->buildMultimodalContent(
			$this->payload->getData(),
			$images['current']
		);

		$data[] = [
			'role' => self::DEFAULT_ROLE,
			'content' => $content,
		];

		return $data;
	}

	/**
	 * @inheritDoc
	 */
	protected function getPostParams(): array
	{
		$postParams = ['messages' => $this->getPreparedMessages()];

		$payload = $this->getPayload();
		if (method_exists($payload, 'getJsonSchema') && $payload->getJsonSchema() !== null)
		{
			$postParams['response_format'] = [
				'type' => 'json_schema',
				'json_schema' => $payload->getJsonSchema(),
			];
			$this->isModeResponseJson = true;
		}
		elseif ($this->isModeResponseJson)
		{
			$postParams['response_format'] = ['type' => 'json_object'];
		}

		return $postParams;
	}

	protected function getCompletionsUrl(): string
	{
		throw new SystemException(
			'getCompletionsUrl() must be overridden in ' . static::class
		);
	}

	public function isPreferredForQuality(?Quality $quality = null): bool
	{
		return false;
	}

	public function getResultFromRaw(mixed $rawResult, bool $cached = false): Result
	{
		$text = $rawResult['choices'][0]['message']['content'] ?? null;
		$dataJson = null;

		$text = $this->restoreReplacements($text);
		$rawResult['choices'][0]['message']['content'] = $text;

		if ($text && $this->isModeResponseJson)
		{
			$text = trim($text, " \n\r\t\v\0`");
			$dataJson = json_decode($text, true) ?? null;
		}

		return new Result($rawResult, $text, $cached, $dataJson);
	}

	public function setUserParameters(array $params): void
	{
		$toSet = [];

		if (isset($params['temperature']))
		{
			$toSet['temperature'] = (float)$params['temperature'];
		}

		if ($params['model'] ?? null)
		{
			$toSet['model'] = (string)$params['model'];
		}

		$this->setParameters($toSet);
	}

	/**
	 * Check if engine is available for current region.
	 */
	public function isAvailable(): bool
	{
		$region = Application::getInstance()->getLicense()->getRegion();

		$availableByRegion = $region === 'ru' || $region === 'by';
		if (!$availableByRegion)
		{
			return false;
		}

		$shouldUseB24 = Bitrix24::shouldUseB24();
		if (!$shouldUseB24)
		{
			return true;
		}

		return Config::getValue('bitrixgpt_vl_enabled') === 'Y';
	}

	/**
	 * @inheritDoc
	 */
	protected function makeRequestParams(array $postParams = []): array
	{
		$params = parent::makeRequestParams($postParams);
		$reasoningEffort = $params['reasoning_effort'] ?? null;
		unset($params['reasoning_effort']);
		$enableThinking = $this->reasoningMode || !empty($reasoningEffort);

		$params['chat_template_kwargs'] = [
			'enable_thinking' => $enableThinking,
		];

		return $params;
	}

	protected function getTokenizer(): GPT
	{
		return ServiceLocator::getInstance()->get(GPT::class);
	}
}
