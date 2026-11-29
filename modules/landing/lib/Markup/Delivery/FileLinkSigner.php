<?php

namespace Bitrix\Landing\Markup\Delivery;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

/**
 * Issuer of signed links to the files of a markup package (API-12).
 *
 * The frame of a custom block has an opaque origin and sends no portal cookies, so a file is
 * served by the signature, not by the session. The signature is made with the portal key and
 * binds the block, the file of its manifest and the expiry. A published link has no expiry;
 * a draft link lives until the end of a window: the expiry is aligned, so the links issued
 * within one window are equal and cacheable. The editor view of a page is issued for a fixed
 * term counted from an anchor of its own - the creation of the carrier block, which no save
 * moves: the editor derives the version of the page from its whole text, links included, so the
 * view of an unchanged page has to be the same at any moment. A view without an anchor is issued
 * for the same term from now, aligned to the day window.
 *
 * A link of the editor view is bound to its holder - the user the view is issued to: the signature
 * binds the user as well, and the serving checks the user on every request (FileAccess), so the
 * term of the link is no term of the access. A draft link without a holder is valid only within
 * the reach of a draft window: a long term without a holder is no link of this signer.
 */
class FileLinkSigner
{
	public const DEFAULT_DRAFT_TTL = 43200;
	public const WINDOW = 21600;
	public const EDITOR_WINDOW = 86400;
	// ten years: the view of an unchanged page keeps its links (VE-REQ-07); the access is the one of the holder
	public const EDITOR_TERM = 315360000;

	private const SALT = 'landing.markup.file';
	private const OPTION_DRAFT_TTL = 'landing_markup_draft_link_ttl';
	private const URL = '/bitrix/services/main/ajax.php?action=landing.markupfile.get';

	/** @var \Closure(): int */
	private \Closure $clock;

	/**
	 * @param callable(): int|null $clock Current unix time; the system time by default.
	 */
	public function __construct(?callable $clock = null)
	{
		$this->clock = $clock ? \Closure::fromCallable($clock) : static fn(): int => time();
	}

	/**
	 * @param int|null $expiresAt Null for a published link.
	 * @param int|null $userId The holder of a link of the editor view; null for a link of anyone.
	 */
	public function sign(int $blockId, int $fileId, ?int $expiresAt, ?int $userId = null): string
	{
		return (new Signer())->getSignature($this->buildValue($blockId, $fileId, $expiresAt, $userId), self::SALT);
	}

	/**
	 * Checks the signature and, for a draft link, that the window is not over yet. A draft link without
	 * a holder whose expiry lies past the reach of a draft window is refused, whatever its signature.
	 * @param int|null $userId The holder the link names; null for a link without one.
	 */
	public function verify(int $blockId, int $fileId, ?int $expiresAt, string $signature, ?int $userId = null): bool
	{
		if ($signature === '' || $blockId <= 0 || $fileId <= 0 || ($userId !== null && $userId <= 0))
		{
			return false;
		}
		if ($expiresAt !== null && $expiresAt < ($this->clock)())
		{
			return false;
		}
		if ($expiresAt !== null && $userId === null && $expiresAt > $this->getUnboundDraftHorizon())
		{
			return false;
		}

		try
		{
			return (new Signer())->validate(
				$this->buildValue($blockId, $fileId, $expiresAt, $userId),
				$signature,
				self::SALT,
			);
		}
		catch (BadSignatureException)
		{
			return false;
		}
	}

	/**
	 * Expiry of the draft links issued now: the lifetime of a draft link, rounded up to the window end.
	 */
	public function getDraftExpiresAt(): int
	{
		return $this->getAlignedExpiresAt(self::WINDOW);
	}

	/**
	 * Expiry of the draft links of the editor view. With an anchor the expiry is the anchor plus the term
	 * of the editor: it does not depend on the moment of the read, so the view of an unchanged page keeps
	 * one version at any moment, whatever is saved meanwhile. Without an anchor - or once the term of the
	 * anchor is nearly over - the term is counted from now and aligned to the end of the editor window.
	 * @param int|null $anchorAt The moment the term is counted from; null for the day window.
	 */
	public function getEditorExpiresAt(?int $anchorAt = null): int
	{
		if ($anchorAt !== null && $anchorAt + self::EDITOR_TERM >= ($this->clock)() + $this->getDraftTtl())
		{
			return $anchorAt + self::EDITOR_TERM;
		}

		return $this->getAlignedExpiresAt(self::EDITOR_WINDOW, self::EDITOR_TERM);
	}

	private function getAlignedExpiresAt(int $window, ?int $term = null): int
	{
		return (int)(ceil((($this->clock)() + ($term ?? $this->getDraftTtl())) / $window) * $window);
	}

	/**
	 * The latest expiry a draft link without a holder may have now: the one of a link issued now by the
	 * longest of the lifetimes, the option and the default.
	 */
	private function getUnboundDraftHorizon(): int
	{
		return ($this->clock)() + max($this->getDraftTtl(), self::DEFAULT_DRAFT_TTL) + self::WINDOW;
	}

	private function getDraftTtl(): int
	{
		$ttl = (int)Option::get('landing', self::OPTION_DRAFT_TTL, self::DEFAULT_DRAFT_TTL);

		return $ttl > 0 ? $ttl : self::DEFAULT_DRAFT_TTL;
	}

	/**
	 * Root relative url of the controller serving the file. The holder goes last: a link without one
	 * is the same as before the holders.
	 * @param int|null $expiresAt Null for a published link.
	 * @param int|null $userId The holder of a link of the editor view; null for a link of anyone.
	 */
	public function getUrl(int $blockId, int $fileId, ?int $expiresAt, ?int $userId = null): string
	{
		return self::URL
			. '&b=' . $blockId
			. '&f=' . $fileId
			. ($expiresAt !== null ? '&e=' . $expiresAt : '')
			. '&s=' . rawurlencode($this->sign($blockId, $fileId, $expiresAt, $userId))
			. ($userId !== null ? '&u=' . $userId : '');
	}

	private function buildValue(int $blockId, int $fileId, ?int $expiresAt, ?int $userId): string
	{
		return $blockId . '.' . $fileId . '.' . ($expiresAt ?? 'public') . ($userId !== null ? '.u' . $userId : '');
	}
}
