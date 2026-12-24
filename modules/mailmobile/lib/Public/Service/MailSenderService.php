<?php

namespace Bitrix\MailMobile\Public\Service;

use Bitrix\MailMobile\Internal\Integration\Main\SenderProvider;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Mail\Converter;

class MailSenderService
{
	private SenderProvider $senderProvider;

	public function __construct()
	{
		$this->senderProvider = new SenderProvider();
	}

	/**
	 * @throws ObjectPropertyException|ArgumentException|SystemException
	 */
	public function getSenderList(?int $userId = null): array
	{
		$context = $this->senderProvider->getUserAvailableSendersWithSignatures($userId);

		return $this->buildSenderList($context);
	}

	/** Captures the complete core event result before converting selected HTML to text. */
	public function prepareSnapshot(int $userId): array
	{
		if ($userId <= 0)
		{
			throw new \InvalidArgumentException('Invalid sender snapshot owner.');
		}
		if (static::class !== self::class)
		{
			return ['mode' => 'ready', 'ready' => $this->getSenderList($userId)];
		}
		class_exists(Converter::class);
		$context = $this->senderProvider->getUserAvailableSendersWithSignatures($userId);
		$signatures = $this->indexSignaturesById($context);
		$bySender = (array)($context['signaturesBySender'] ?? []);
		$senders = [];
		foreach ((array)($context['senders'] ?? []) as $sender)
		{
			$row = $this->buildSender([
				'email' => $sender['email'] ?? '',
				'name' => $sender['name'] ?? '',
				'id' => $sender['userId'] ?? 0,
				'isUser' => true,
			]);
			$row['selectedSignatureHtml'] = $this->resolveSelectedSignatureText(
				(string)($sender['formated'] ?? ''), $signatures, $bySender,
			);
			$senders[] = $row;
		}
		$snapshot = ['version' => 1, 'ownerId' => $userId, 'legacySenders' => $senders];
		try
		{
			$snapshot = self::copySnapshot($snapshot);
			self::assertSnapshot($userId, $snapshot);
		}
		catch (\InvalidArgumentException)
		{
			return ['mode' => 'ready', 'ready' => self::materializeSenders($senders)];
		}

		return ['mode' => 'snapshot', 'snapshot' => $snapshot];
	}

	public static function materializeSnapshot(int $userId, array $snapshot): array
	{
		self::assertSnapshot($userId, $snapshot);

		return self::materializeSenders($snapshot['legacySenders']);
	}

	private static function materializeSenders(array $rows): array
	{
		$senders = [];
		foreach ($rows as $sender)
		{
			$html = $sender['selectedSignatureHtml'];
			unset($sender['selectedSignatureHtml']);
			$sender['signature'] = $html === '' ? '' : Converter::htmlToText($html);
			$senders[] = $sender;
		}

		return $senders;
	}

	private static function assertSnapshot(int $userId, array $snapshot): void
	{
		if ($userId <= 0 || ($snapshot['version'] ?? null) !== 1 || ($snapshot['ownerId'] ?? null) !== $userId
			|| !is_array($snapshot['legacySenders'] ?? null))
		{
			throw new \InvalidArgumentException('Invalid sender snapshot owner, version or shape.');
		}
		self::copySnapshot($snapshot);
		foreach ($snapshot['legacySenders'] as $sender)
		{
			if (!is_array($sender) || !is_string($sender['email'] ?? null) || !is_string($sender['name'] ?? null)
				|| !is_int($sender['id'] ?? null) || !is_bool($sender['isUser'] ?? null)
				|| !is_string($sender['selectedSignatureHtml'] ?? null))
			{
				throw new \InvalidArgumentException('Invalid sender snapshot row.');
			}
		}
	}

	private static function copySnapshot(array $source, int $depth = 0): array
	{
		if ($depth > 64)
		{
			throw new \InvalidArgumentException('Invalid sender snapshot depth.');
		}
		$copy = [];
		foreach ($source as $key => $value)
		{
			if (\ReflectionReference::fromArrayElement($source, $key) !== null
				|| (!is_scalar($value) && $value !== null && !is_array($value)))
			{
				throw new \InvalidArgumentException('Invalid sender snapshot value.');
			}
			$copy[$key] = is_array($value) ? self::copySnapshot($value, $depth + 1) : $value;
		}

		return $copy;
	}

	private function buildSenderList(array $context): array
	{
		$signaturesById = $this->indexSignaturesById($context);
		$signaturesBySender = (array)($context['signaturesBySender'] ?? []);
		$senders = [];

		foreach ((array)($context['senders'] ?? []) as $sender)
		{
			$builtSender = $this->buildSender([
				'email' => $sender['email'] ?? '',
				'name' => $sender['name'] ?? '',
				'id' => $sender['userId'] ?? 0,
				'isUser' => true,
			]);

			$htmlSignature = $this->resolveSelectedSignatureText(
				(string)($sender['formated'] ?? ''),
				$signaturesById,
				$signaturesBySender,
			);
			$builtSender['signature'] = $htmlSignature === '' ? '' : Converter::htmlToText($htmlSignature);

			$senders[] = $builtSender;
		}

		return $senders;
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<int, array<string, mixed>>
	 */
	private function indexSignaturesById(array $context): array
	{
		$signaturesById = [];
		foreach ((array)($context['signatures'] ?? []) as $signature)
		{
			$id = is_array($signature) ? (int)($signature['id'] ?? 0) : 0;
			if ($id > 0)
			{
				$signaturesById[$id] = $signature;
			}
		}

		return $signaturesById;
	}

	/**
	 * Signature the core preselected for the sender, with macros already resolved.
	 *
	 * @param array<int, array<string, mixed>> $signaturesById
	 * @param array<string, mixed> $signaturesBySender
	 */
	private function resolveSelectedSignatureText(
		string $senderKey,
		array $signaturesById,
		array $signaturesBySender,
	): string
	{
		if ($senderKey === '')
		{
			return '';
		}

		$selectedId = (int)($signaturesBySender[$senderKey]['selectedSignatureId'] ?? 0);
		$signature = $signaturesById[$selectedId] ?? null;
		if (!is_array($signature))
		{
			return '';
		}

		$senderTexts = (array)($signature['senderTexts'] ?? []);

		return (string)($senderTexts[$senderKey] ?? $signature['signature'] ?? '');
	}

	private function buildSender(array $props): array
	{
		$whiteListKeys = [
			'email' => '',
			'name' => '',
			'id' => 0,
			'isUser' => false,
		];

		$sender = [];
		foreach ($whiteListKeys as $key => $value)
		{
			if (isset($props[$key]) && $props[$key])
			{
				if ($key === 'id')
				{
					$props[$key] = (int)$props[$key];
				}

				$sender[$key] = $props[$key];
			}
			else
			{
				$sender[$key] = $value;
			}
		}

		return $sender;
	}
}
