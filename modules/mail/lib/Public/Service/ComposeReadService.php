<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Integration\Main\Sender\SignatureHandler;
use Bitrix\Mail\Internal\Exception;
use Bitrix\Mail\Internal\Repository\DraftRepository;
use Bitrix\Mail\Internal\Service\Draft\DraftRecipientPhotos;
use Bitrix\Mail\Internal\Service\Draft\DraftService;
use Bitrix\Mail\Internals\DraftTable;
use Bitrix\Mail\Public\Exception\SignaturePreparationException;
use Bitrix\Mail\Service\SharedSignature\SignatureContextService;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Mail\Converter;
use Bitrix\Main\Mail\Sender;
use Bitrix\Main\Result;

class ComposeReadService
{
	private readonly SignatureContextService $signatureContextService;
	private readonly DraftService $draftService;
	private readonly DraftRecipientPhotos $recipientPhotos;

	public function __construct(
		?SignatureContextService $signatureContextService = null,
		?DraftService $draftService = null,
		?DraftRecipientPhotos $recipientPhotos = null,
	)
	{
		$this->signatureContextService = $signatureContextService ?? new SignatureContextService();
		$this->draftService = $draftService ?? new DraftService();
		$this->recipientPhotos = $recipientPhotos ?? new DraftRecipientPhotos();
	}

	/**
	 * Completes sender events, migration and signature materialization before a caller releases its session.
	 *
	 * @param int $userId
	 * @return ComposeReadContext
	 */
	public function prepare(int $userId): ComposeReadContext
	{
		if ($userId <= 0)
		{
			throw new \InvalidArgumentException('Invalid compose context owner.');
		}

		try
		{
			$prepared = SignatureHandler::prepareRead(
				$userId,
				$this->signatureContextService,
				$this->loadCoreSenderContext(...),
			);
		}
		catch (Exception\SignaturePreparationException $exception)
		{
			throw new SignaturePreparationException(
				$exception->getMessage(),
				$exception->getCode(),
				$exception->getPrevious(),
			);
		}
		$signatureContext = $this->signatureContextService->getPreparedContext($userId, $prepared['prepared']);

		return new ComposeReadContext($userId, [
			'senders' => $this->buildLegacySenders($prepared['core']),
			'signatureContext' => Feature::isMobileSignaturesAvailable() ? $signatureContext->toArray() : null,
		]);
	}

	/** Prepares HTML for a canonical pure materializer, or completes an eager fallback. */
	public function prepareSnapshot(int $userId): array
	{
		if ($userId <= 0)
		{
			throw new \InvalidArgumentException('Invalid compose context owner.');
		}
		if (static::class !== self::class)
		{
			return ['mode' => 'ready', 'ready' => $this->prepare($userId)];
		}
		class_exists(Result::class);
		class_exists(ErrorCollection::class);
		class_exists(ComposeReadContext::class);
		try
		{
			$prepared = SignatureHandler::prepareReadSnapshot(
				$userId,
				$this->signatureContextService,
				$this->loadCoreSenderContext(...),
			);
		}
		catch (Exception\SignaturePreparationException $exception)
		{
			throw new SignaturePreparationException(
				$exception->getMessage(),
				$exception->getCode(),
				$exception->getPrevious(),
			);
		}
		$legacySenders = self::prepareLegacySenderSnapshot($prepared['core']);
		$mobileSignaturesAvailable = Feature::isMobileSignaturesAvailable();
		$signaturePreparation = $prepared['prepared'];
		$snapshot = [
			'version' => 1,
			'ownerId' => $userId,
			'signatureSnapshot' => $signaturePreparation['snapshot'] ?? null,
			'legacySenders' => $legacySenders,
			'mobileSignaturesAvailable' => $mobileSignaturesAvailable,
		];
		try
		{
			self::assertSnapshot($userId, $snapshot);
		}
		catch (\InvalidArgumentException)
		{
			$signatureContext = $signaturePreparation['mode'] === 'snapshot'
				? SignatureContextService::materializeReadSnapshot($userId, $signaturePreparation['snapshot'])
				: $this->signatureContextService->getPreparedContext($userId, $signaturePreparation['prepared'])
			;

			return ['mode' => 'ready', 'ready' => new ComposeReadContext($userId, [
				'senders' => self::materializeLegacySenders($legacySenders),
				'signatureContext' => $mobileSignaturesAvailable ? $signatureContext->toArray() : null,
			])];
		}

		return ['mode' => 'snapshot', 'snapshot' => $snapshot];
	}

	public static function materializeSnapshot(int $userId, array $snapshot): Result
	{
		self::assertSnapshot($userId, $snapshot);
		$context = SignatureContextService::materializeReadSnapshot($userId, $snapshot['signatureSnapshot']);

		return (new Result())->setData([
			'senders' => self::materializeLegacySenders($snapshot['legacySenders']),
			'signatureContext' => $snapshot['mobileSignaturesAvailable'] ? $context->toArray() : null,
		]);
	}

	private static function prepareLegacySenderSnapshot(array $context): array
	{
		$signatures = array_column((array)($context['signatures'] ?? []), null, 'id');
		$senders = [];
		foreach ((array)($context['senders'] ?? []) as $sender)
		{
			$key = (string)($sender['formated'] ?? '');
			$selectedId = (int)($context['signaturesBySender'][$key]['selectedSignatureId'] ?? 0);
			$signature = $signatures[$selectedId] ?? [];
			$text = $key === '' ? '' : (string)($signature['senderTexts'][$key] ?? $signature['signature'] ?? '');
			$senders[] = [
				'email' => ($sender['email'] ?? '') ?: '',
				'name' => ($sender['name'] ?? '') ?: '',
				'id' => (int)($sender['userId'] ?? 0),
				'isUser' => true,
				'selectedSignatureHtml' => $text,
			];
		}

		return $senders;
	}

	private static function materializeLegacySenders(array $senders): array
	{
		$result = [];
		foreach ($senders as $sender)
		{
			$text = $sender['selectedSignatureHtml'];
			$result[] = [
				'email' => $sender['email'],
				'name' => $sender['name'],
				'id' => $sender['id'],
				'isUser' => $sender['isUser'],
				'signature' => $text === '' ? '' : Converter::htmlToText($text),
			];
		}

		return $result;
	}

	private static function assertSnapshot(int $userId, array $snapshot): void
	{
		if (
			$userId <= 0
			|| ($snapshot['version'] ?? null) !== 1
			|| ($snapshot['ownerId'] ?? null) !== $userId
			|| !is_array($snapshot['signatureSnapshot'] ?? null)
			|| ($snapshot['signatureSnapshot']['ownerId'] ?? null) !== $userId
			|| ($snapshot['signatureSnapshot']['version'] ?? null) !== 1
			|| !is_bool($snapshot['mobileSignaturesAvailable'] ?? null)
			|| !is_array($snapshot['legacySenders'] ?? null)
		)
		{
			throw new \InvalidArgumentException('Invalid compose snapshot owner, version or shape.');
		}
		self::assertScalarSnapshot($snapshot);
		foreach ($snapshot['legacySenders'] as $sender)
		{
			if (
				!is_array($sender)
				|| !is_string($sender['email'] ?? null)
				|| !is_string($sender['name'] ?? null)
				|| !is_int($sender['id'] ?? null)
				|| !is_bool($sender['isUser'] ?? null)
				|| !is_string($sender['selectedSignatureHtml'] ?? null)
			)
			{
				throw new \InvalidArgumentException('Invalid compose snapshot sender.');
			}
		}
	}

	private static function assertScalarSnapshot(array $values): void
	{
		foreach ($values as $key => $value)
		{
			if (\ReflectionReference::fromArrayElement($values, $key) !== null)
			{
				throw new \InvalidArgumentException('References are not allowed in a compose snapshot.');
			}
			if (is_array($value))
			{
				self::assertScalarSnapshot($value);
			}
			elseif (!is_scalar($value) && $value !== null)
			{
				throw new \InvalidArgumentException('Invalid compose snapshot value.');
			}
		}
	}

	/**
	 * Returns the same availability and retention contract as the standalone draft config.
	 *
	 * @return array{available: bool, retentionDays: int}
	 */
	public function getConfig(): array
	{
		return [
			'available' => Feature::isInternalDraftsAvailable(),
			'retentionDays' => DraftRepository::RETENTION_DAYS,
		];
	}

	/**
	 * Reads an owned mail draft, including current attachment links and recipient photos.
	 *
	 * @param int $userId
	 * @param int $draftId
	 * @return Result
	 */
	public function getDraft(int $userId, int $draftId): Result
	{
		if (!Feature::isInternalDraftsAvailable())
		{
			return (new Result())->addError(new Error('Feature is unavailable.', 'FEATURE_DISABLED'));
		}
		$result = $this->draftService->get($userId, $draftId, DraftTable::CONTEXT_MAIL);
		if (!$result->isSuccess())
		{
			$failure = new Result();
			foreach ($result->getErrors() as $error)
			{
				$failure->addError(new Error('Draft operation failed.', (string)$error->getCode()));
			}

			return $failure;
		}
		$data = $result->getData();
		if (is_array($data['draft']['snapshot'] ?? null))
		{
			$data['draft']['snapshot'] = $this->recipientPhotos->apply($data['draft']['snapshot']);
			$result->setData($data);
		}

		return $result;
	}

	/**
	 * Returns ready sender data for its owner without repeating preparation.
	 *
	 * @param int $userId
	 * @param ComposeReadContext $context
	 * @return Result
	 */
	public function getSenderContext(int $userId, ComposeReadContext $context): Result
	{
		$data = $context->getForUser($userId);
		if ($data === null)
		{
			return (new Result())->addError(new Error('Compose context owner mismatch.', 'COMPOSE_CONTEXT_OWNER_MISMATCH'));
		}

		return (new Result())->setData($data);
	}

	protected function loadCoreSenderContext(int $userId): array
	{
		return method_exists(Sender::class, 'prepareUserMailboxesWithSignatures')
			? Sender::prepareUserMailboxesWithSignatures($userId)
			: ['senders' => Sender::prepareUserMailboxes($userId)];
	}

	private function buildLegacySenders(array $context): array
	{
		$signatures = array_column((array)($context['signatures'] ?? []), null, 'id');
		$senders = [];
		foreach ((array)($context['senders'] ?? []) as $sender)
		{
			$key = (string)($sender['formated'] ?? '');
			$selectedId = (int)($context['signaturesBySender'][$key]['selectedSignatureId'] ?? 0);
			$signature = $signatures[$selectedId] ?? [];
			$text = $key === '' ? '' : (string)($signature['senderTexts'][$key] ?? $signature['signature'] ?? '');
			$senders[] = [
				'email' => ($sender['email'] ?? '') ?: '',
				'name' => ($sender['name'] ?? '') ?: '',
				'id' => (int)($sender['userId'] ?? 0),
				'isUser' => true,
				'signature' => $text === '' ? '' : Converter::htmlToText($text),
			];
		}

		return $senders;
	}
}
