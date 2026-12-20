<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Service\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Integration\Main\AnnualSummarySign;
use Bitrix\Intranet\Public\Provider\AnnualSummary\CardsProvider;
use Bitrix\Intranet\Public\Provider\Portal\DomainProvider;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Security\Sign\BadSignatureException;

final class CardSharing
{
	private const SHORT_CODE_ATTEMPTS = 5;

	private readonly AnnualSummarySign $signer;
	private readonly CardAccess $access;

	public function __construct()
	{
		$this->signer = new AnnualSummarySign();
		$this->access = new CardAccess();
	}

	public function getForUser(int $actorId, string $signedUserId, string $signedType): Card
	{
		if ($actorId <= 0)
		{
			throw new AccessDeniedException();
		}

		try
		{
			$type = $this->signer->unsign($signedType);
		}
		catch (BadSignatureException)
		{
			return $this->getPublished($signedUserId, $signedType);
		}

		$ownerId = $this->getOwnerId($signedUserId);
		if (!$this->access->canReadOwn($actorId, $ownerId))
		{
			throw new AccessDeniedException();
		}

		return $this->getCard($ownerId, $type);
	}

	public function publish(int $actorId, string $signedUserId, string $signedType, string $languageId): string
	{
		$ownerId = $this->getOwnerId($signedUserId);
		if (!$this->isValidLanguageId($languageId))
		{
			throw new AccessDeniedException();
		}

		try
		{
			$type = $this->signer->unsign($signedType);
			if (!$this->access->canPublish($actorId, $ownerId, $type))
			{
				throw new AccessDeniedException();
			}

			$this->getCard($ownerId, $type);
			$publication = $this->signer->signPublication($ownerId, $type);
		}
		catch (BadSignatureException)
		{
			throw new AccessDeniedException();
		}

		$uri = (new DomainProvider())->getUri();
		$path = '/pub/annual_summary/' . rawurlencode($signedUserId) . '/' . rawurlencode($publication)
			. '/?user_lang=' . rawurlencode($languageId)
		;
		$code = $this->storeShortCode($path);

		return $uri->setPath('/pub/annuals/' . $code . '/')->getLocator();
	}

	/**
	 * @return array{signedUserId: string, signedType: string}
	 */
	public function resolveShortCode(string $code): array
	{
		$tokens = $this->getShortCodeTokens($code);
		$this->getPublished(...$tokens);

		return $tokens;
	}

	public function getPublished(string $signedUserId, string $signedType): Card
	{
		$ownerId = $this->getOwnerId($signedUserId);
		try
		{
			$publication = $this->signer->unsignPublication($signedType);
		}
		catch (BadSignatureException)
		{
			throw new AccessDeniedException();
		}

		$type = $publication['type'];
		if (!$this->access->canReadPublished($ownerId, $publication['ownerId'], $type))
		{
			throw new AccessDeniedException();
		}

		return $this->getCard($ownerId, $type);
	}

	public function getPublishedByShortCode(string $code): Card
	{
		return $this->getPublished(...$this->getShortCodeTokens($code));
	}

	private function getOwnerId(string $signedUserId): int
	{
		try
		{
			$id = $this->signer->unsign($signedUserId);
		}
		catch (BadSignatureException)
		{
			throw new AccessDeniedException();
		}

		$ownerId = (int)$id;
		if ($ownerId <= 0 || (string)$ownerId !== $id)
		{
			throw new AccessDeniedException();
		}

		return $ownerId;
	}

	private function getCard(int $ownerId, string $type): Card
	{
		try
		{
			return CardsProvider::getCard($ownerId, $type);
		}
		catch (ArgumentException)
		{
			throw new AccessDeniedException();
		}
	}

	/**
	 * @return array{signedUserId: string, signedType: string}
	 */
	private function getShortCodeTokens(string $code): array
	{
		if (preg_match('/^~(?:[A-Za-z0-9]{5}|[a-f0-9]{32})$/D', $code) !== 1)
		{
			throw new AccessDeniedException();
		}

		$path = \CBXShortUri::GetUri($code)['URI'] ?? '';
		if (preg_match(
			'#^/pub/annual_summary/(?<owner>[a-zA-Z0-9.%]+)/(?<type>[a-zA-Z0-9._%]+)/?'
				. '(?:\?user_lang=(?<language>(?:[a-zA-Z0-9._~-]|%[A-F0-9]{2})+))?$#D',
			$path,
			$matches,
		) !== 1)
		{
			throw new AccessDeniedException();
		}

		if (isset($matches['language']))
		{
			$languageId = rawurldecode($matches['language']);
			if (!$this->isValidLanguageId($languageId) || rawurlencode($languageId) !== $matches['language'])
			{
				throw new AccessDeniedException();
			}
		}

		return [
			'signedUserId' => rawurldecode($matches['owner']),
			'signedType' => rawurldecode($matches['type']),
		];
	}

	private function isValidLanguageId(string $languageId): bool
	{
		return mb_check_encoding($languageId, 'UTF-8') && mb_strlen($languageId, 'UTF-8') === 2;
	}

	private function storeShortCode(string $path): string
	{
		try
		{
			for ($attempt = 0; $attempt < self::SHORT_CODE_ATTEMPTS; $attempt++)
			{
				$code = '~' . bin2hex(random_bytes(16));
				if (\CBXShortUri::GetUri($code) !== null)
				{
					continue;
				}

				$id = \CBXShortUri::Add(['SHORT_URI' => $code, 'URI' => $path, 'STATUS' => 301]);
				if (!$id)
				{
					break;
				}

				if ((\CBXShortUri::GetUri($code)['URI'] ?? null) === $path)
				{
					return $code;
				}
			}
		}
		catch (\Random\RandomException | SqlQueryException)
		{
			throw new AccessDeniedException();
		}

		throw new AccessDeniedException();
	}
}
